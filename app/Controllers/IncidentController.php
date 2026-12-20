<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ParcHelpers;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Repositories\BusRepository;
use App\Repositories\DepartureRepository;
use App\Repositories\IncidentRepository;
use DateTimeImmutable;

/**
 * Incidents : déclaration, suivi du cycle de vie (ouvert, en cours, résolu, clos), modification, suppression.
 *
 * Droits « chauffeur » (vérifiés côté serveur) :
 *  - incidents.view_own : ne voit que les incidents qui le concernent (driver_id = chauffeur du compte) ; un incident
 *    d'un autre chauffeur répond 404 ;
 *  - incidents.report : déclare un incident ; le chauffeur est celui du compte connecté (la valeur du formulaire est ignorée).
 */
final class IncidentController
{
    use ParcHelpers;

    public const TYPE_LABELS = [
        'breakdown' => 'Panne', 'accident' => 'Accident', 'delay' => 'Retard', 'passenger' => 'Passager',
        'traffic' => 'Circulation', 'other' => 'Autre',
    ];
    public const SEVERITY_LABELS = ['minor' => 'Mineur', 'major' => 'Majeur', 'critical' => 'Critique'];
    public const STATUS_LABELS   = ['open' => 'Ouvert', 'in_progress' => 'En cours', 'resolved' => 'Résolu', 'closed' => 'Clos'];

    private const DATETIME = 'regex:/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}$/';

    private const FIELDS = ['type', 'severity', 'occurred_at', 'description', 'bus_id', 'driver_id', 'departure_id'];

    private const LABELS = [
        'type' => 'Le type', 'severity' => 'La gravité', 'occurred_at' => 'La date', 'description' => 'La description',
        'bus_id' => 'Le bus', 'driver_id' => 'Le chauffeur', 'departure_id' => 'Le départ',
        'status' => 'Le statut', 'resolution' => 'La résolution',
    ];

    public function index(Request $request): Response
    {
        $this->requireAny(['incidents.view', 'incidents.view_own']);
        $all   = Auth::can('incidents.view');
        $own   = $all ? null : $this->requireOwnDriverId();

        $filters = [
            'status'    => $this->text($request->query('status')),
            'severity'  => $this->text($request->query('severity')),
            'type'      => $this->text($request->query('type')),
            'bus_id'    => $all ? $this->text($request->query('bus_id')) : '',
            'active'    => $this->text($request->query('active')) === '1' ? '1' : '',
            'date_from' => $this->text($request->query('date_from')),
            'date_to'   => $this->text($request->query('date_to')),
        ];
        $search = $filters + ['driver_id' => $own !== null ? (string) $own : ($all ? $this->text($request->query('driver_id')) : '')];
        $filters['driver_id'] = $all ? $this->text($request->query('driver_id')) : '';

        $repo   = new IncidentRepository();
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = $repo->search($search, $page, 20);
        foreach ($result['items'] as $i => $inc) {
            $result['items'][$i]['when_local'] = $repo->toLocal($inc['occurred_at']);
        }

        return Response::html(View::render('incidents/index', [
            'title'          => 'Incidents',
            'user'           => Auth::user(),
            'result'         => $result,
            'filters'        => $filters,
            'all'            => $all,
            'buses'          => $all ? $this->busOptions() : [],
            'drivers'        => $all ? $this->driverOptions() : [],
            'typeLabels'     => self::TYPE_LABELS,
            'severityLabels' => self::SEVERITY_LABELS,
            'statusLabels'   => self::STATUS_LABELS,
            'can'            => $this->can(),
        ]));
    }

    public function show(Request $request, int $id): Response
    {
        return $this->showPage($id, [], []);
    }

    public function create(Request $request): Response
    {
        $this->requireAny(['incidents.create', 'incidents.report']);
        $own = $this->ownDriver();
        return $this->form('create', ['occurred_at' => $this->nowLocalInput(), 'severity' => 'minor', 'type' => 'breakdown',
            'bus_id' => $this->text($request->query('bus_id'))], [], null, $own);
    }

    public function store(Request $request): Response
    {
        $this->requireAny(['incidents.create', 'incidents.report']);
        $own   = $this->ownDriver();
        $repo  = new IncidentRepository();
        $check = Validator::make($request->all(), $this->rules() + [
            'bus_id' => 'nullable|int|min:1', 'driver_id' => 'nullable|int|min:1', 'departure_id' => 'nullable|int|min:1',
        ], self::LABELS);
        $old    = $this->oldFromRequest($request, self::FIELDS);
        $errors = $check->errors();
        $when   = $this->toUtcField($repo, $check->validated(), $errors);
        if ($errors !== []) {
            return $this->form('create', $old, $errors, null, $own, 422);
        }

        $v    = $check->validated();
        $data = [
            'type'        => $v['type'],
            'severity'    => $v['severity'],
            'occurred_at' => $when,
            'description' => $v['description'],
            'bus_id'      => $v['bus_id'] ?? null,
            // mode « chauffeur » : l'incident est toujours rattaché au chauffeur du compte, quoi qu'envoie le formulaire
            'driver_id'    => $own !== null ? (int) $own['id'] : ($v['driver_id'] ?? null),
            'departure_id' => $own !== null ? null : ($v['departure_id'] ?? null),
        ];

        try {
            $id = $repo->report($data, (int) Auth::id());
        } catch (BusinessRuleException $e) {
            return $this->form('create', $old, $this->ruleErrors($e), null, $own, 422);
        }

        Audit::log('incident.reported', 'incidents', $id, null, $data);
        Session::flash('success', 'L\'incident a été déclaré.');
        return Response::redirect($this->canView() ? sprintf('/incidents/%d', $id) : '/incidents/nouveau');
    }

    public function edit(Request $request, int $id): Response
    {
        $repo = new IncidentRepository();
        $inc  = $repo->findOrFail($id);
        if ($inc['status'] === 'closed') {
            return $this->flashError('Un incident clos n\'est plus modifiable.', sprintf('/incidents/%d', $id));
        }
        return $this->form('edit', $this->oldFromRow($inc, self::FIELDS) + ['occurred_at' => $this->datetimeInput($inc['occurred_at'])], [], $id, null);
    }

    public function update(Request $request, int $id): Response
    {
        $repo = new IncidentRepository();
        $inc  = $repo->findOrFail($id);
        $check = Validator::make($request->all(), $this->rules(), self::LABELS);
        $old    = $this->oldFromRequest($request, self::FIELDS);
        $errors = $check->errors();
        $when   = $this->toUtcField($repo, $check->validated(), $errors);
        if ($errors !== []) {
            return $this->form('edit', $old, $errors, $id, null, 422);
        }

        $v = $check->validated();
        try {
            $repo->update($id, ['type' => $v['type'], 'severity' => $v['severity'], 'occurred_at' => $when, 'description' => $v['description']]);
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $old, $this->ruleErrors($e), $id, null, 422);
        }

        Audit::log('incident.updated', 'incidents', $id, array_intersect_key($inc, $v), $v);
        Session::flash('success', 'L\'incident a été modifié.');
        return Response::redirect(sprintf('/incidents/%d', $id));
    }

    /** Change le statut : in_progress, resolved (résolution obligatoire) ou closed. */
    public function changeStatus(Request $request, int $id): Response
    {
        (new IncidentRepository())->findOrFail($id);
        $check = Validator::make($request->all(), [
            'status'     => 'required|in:in_progress,resolved,closed',
            'resolution' => 'nullable|string|max:5000',
        ], self::LABELS);
        $old = $this->oldFromRequest($request, ['status', 'resolution']);
        if ($check->fails()) {
            return $this->showPage($id, $check->errors(), $old, 422);
        }

        $v = $check->validated();
        try {
            (new IncidentRepository())->changeStatus($id, (string) $v['status'], $v['resolution'] ?? null);
        } catch (BusinessRuleException $e) {
            return $this->showPage($id, ['_global' => $e->getMessage()], $old, 422);
        }

        Audit::log('incident.status_changed', 'incidents', $id, null, ['status' => $v['status']]);
        Session::flash('success', 'Le statut de l\'incident a été mis à jour.');
        return Response::redirect(sprintf('/incidents/%d', $id));
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new IncidentRepository();
        $inc  = $repo->findOrFail($id);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer cet incident.', sprintf('/incidents/%d', $id));
        }

        $repo->delete($id);
        Audit::log('incident.deleted', 'incidents', $id, array_intersect_key($inc, array_flip(['type', 'severity', 'status', 'bus_id', 'driver_id'])), null);
        Session::flash('success', 'L\'incident a été supprimé.');
        return Response::redirect('/incidents');
    }

    // ------------------------------------------------------------------ outils

    private function canView(): bool
    {
        return $this->canAny(['incidents.view', 'incidents.view_own']);
    }

    /** @throws ForbiddenException compte non rattaché à un chauffeur */
    private function requireOwnDriverId(): int
    {
        $id = $this->ownDriverId();
        if ($id === null) {
            throw new ForbiddenException('Votre compte n\'est lié à aucun chauffeur : demandez à votre responsable de le rattacher à votre fiche.');
        }
        return $id;
    }

    /**
     * Chauffeur imposé pour un utilisateur qui n'a que incidents.report ; null pour un gestionnaire (incidents.create).
     *
     * @return array<string, mixed>|null
     */
    private function ownDriver(): ?array
    {
        if (Auth::can('incidents.create')) {
            return null;
        }
        $id = $this->requireOwnDriverId();
        return ['id' => $id] + ((new \App\Repositories\DriverRepository())->find($id) ?? []);
    }

    /** @return array<string, string> */
    private function rules(): array
    {
        return [
            'type'        => 'required|in:breakdown,accident,delay,passenger,traffic,other',
            'severity'    => 'required|in:minor,major,critical',
            'occurred_at' => 'required|' . self::DATETIME,
            'description' => 'required|string|min:3|max:5000',
        ];
    }

    /**
     * @param array<string, mixed>  $v
     * @param array<string, string> $errors
     */
    private function toUtcField(IncidentRepository $repo, array $v, array &$errors): ?string
    {
        if (isset($errors['occurred_at']) || ($v['occurred_at'] ?? null) === null) {
            return null;
        }
        try {
            return $repo->toUtc((string) $v['occurred_at']);
        } catch (BusinessRuleException $e) {
            $errors['occurred_at'] = $e->getMessage();
            return null;
        }
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create' => $this->canAny(['incidents.create', 'incidents.report']),
            'edit'   => Auth::can('incidents.edit'),
            'delete' => Auth::can('incidents.delete'),
            'upload' => Auth::can('documents.create'),
        ];
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $old
     */
    private function showPage(int $id, array $errors, array $old, int $status = 200): Response
    {
        $this->requireAny(['incidents.view', 'incidents.view_own']);
        $repo = new IncidentRepository();
        $inc  = $repo->findOrFail($id);

        if (!Auth::can('incidents.view')) {                       // droit « own » : uniquement les incidents qui le concernent
            if ((int) $inc['driver_id'] !== $this->requireOwnDriverId()) {
                throw new NotFoundException('Ressource introuvable.');
            }
        }

        $inc['when_local']     = $repo->toLocal($inc['occurred_at']);
        $inc['resolved_local'] = $repo->toLocal($inc['resolved_at']);
        $bus = $inc['bus_id'] !== null ? (new BusRepository())->find((int) $inc['bus_id']) : null;
        $driver = $inc['driver_id'] !== null ? (new \App\Repositories\DriverRepository())->find((int) $inc['driver_id']) : null;
        $departure = $inc['departure_id'] !== null ? (new DepartureRepository())->find((int) $inc['departure_id']) : null;

        return Response::html(View::render('incidents/show', [
            'title'          => 'Incident',
            'user'           => Auth::user(),
            'inc'            => $inc,
            'bus'            => $bus,
            'driver'         => $driver,
            'departure'      => $departure,
            'typeLabels'     => self::TYPE_LABELS,
            'severityLabels' => self::SEVERITY_LABELS,
            'statusLabels'   => self::STATUS_LABELS,
            'errors'         => $errors,
            'old'            => $old + ['status' => '', 'resolution' => (string) ($inc['resolution'] ?? '')],
            'documents'      => $this->documentsOf('incident', $id),
            'can'            => $this->can(),
        ]), $status);
    }

    /**
     * @param array<string, string>     $old
     * @param array<string, string>     $errors
     * @param array<string, mixed>|null $own
     */
    private function form(string $mode, array $old, array $errors, ?int $id, ?array $own, int $status = 200): Response
    {
        $departures = [];
        if ($mode === 'create' && $own === null) {
            $today = new DateTimeImmutable($this->today());
            $repo  = new DepartureRepository();
            $departures = $repo->search(['date_from' => $today->modify('-14 days')->format('Y-m-d'), 'date_to' => $today->modify('+1 day')->format('Y-m-d')], 1, 100)['items'];
            foreach ($departures as $i => $d) {
                $departures[$i]['label'] = $this->toLocal($d['scheduled_departure_at']) . ' — ' . $d['route_code'] . ($d['plate_number'] !== null ? ' (' . $d['plate_number'] . ')' : '');
            }
        }

        return Response::html(View::render('incidents/form', [
            'title'          => $mode === 'create' ? 'Déclarer un incident' : 'Modifier l\'incident',
            'user'           => Auth::user(),
            'mode'           => $mode,
            'id'             => $id,
            'old'            => $old,
            'errors'         => $errors,
            'buses'          => $mode === 'create' ? $this->busOptions() : [],
            'drivers'        => ($mode === 'create' && $own === null) ? $this->driverOptions() : [],
            'departures'     => $departures,
            'own'            => $own,
            'typeLabels'     => self::TYPE_LABELS,
            'severityLabels' => self::SEVERITY_LABELS,
            'can'            => $this->can(),
        ]), $status);
    }
}
