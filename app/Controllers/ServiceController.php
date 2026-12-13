<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ExploitationHelpers;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\BusinessRuleException;
use App\Repositories\DepartureRepository;
use App\Repositories\RouteRepository;
use App\Repositories\ServiceRepository;
use DateTimeImmutable;

/** Services (horaires récurrents d'une ligne) et génération de leurs départs. */
final class ServiceController
{
    use ExploitationHelpers;

    public const WEEKDAYS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

    private const FIELDS = ['route_id', 'name', 'departure_time', 'valid_from', 'valid_to', 'is_active'];

    private const RULES = [
        'name'           => 'required|string|min:2|max:120',
        'departure_time' => 'required|time',
        'valid_from'     => 'required|date',
        'valid_to'       => 'nullable|date',
        'is_active'      => 'bool',
    ];

    private const LABELS = [
        'route_id'       => 'La ligne',
        'name'           => 'Le nom du service',
        'departure_time' => 'L\'heure de départ',
        'valid_from'     => 'Le début de validité',
        'valid_to'       => 'La fin de validité',
        'date_from'      => 'La date de début',
        'date_to'        => 'La date de fin',
    ];

    public function index(Request $request): Response
    {
        $filters = [
            'q'         => $this->text($request->query('q')),
            'route_id'  => $this->text($request->query('route_id')),
            'is_active' => $this->text($request->query('is_active')),
        ];
        $page = max(1, (int) $this->text($request->query('page', '1')));

        return Response::html(View::render('services/index', [
            'title'    => 'Services - Réseau',
            'user'     => Auth::user(),
            'result'   => (new ServiceRepository())->search($filters, $page, 20),
            'filters'  => $filters,
            'routes'   => (new RouteRepository())->all([], 'code ASC'),
            'weekdays' => self::WEEKDAYS,
            'can'      => $this->can(),
        ]));
    }

    public function show(Request $request, int $id): Response
    {
        return $this->showPage($id, [], []);
    }

    public function create(Request $request): Response
    {
        return $this->form('create', ['is_active' => '1', 'valid_from' => $this->today()], [], [1, 2, 3, 4, 5], null);
    }

    public function store(Request $request): Response
    {
        $repo = new ServiceRepository();
        $days = $this->days($request);
        $rules = self::RULES + ['route_id' => 'required|int|min:1'];
        [$data, $errors] = $this->validate($request, $rules, $days);

        if ($errors !== []) {
            return $this->form('create', $this->oldFromRequest($request, self::FIELDS), $errors, $days, null, 422);
        }

        try {
            $id = $repo->create($data, $days);
        } catch (BusinessRuleException $e) {
            return $this->form('create', $this->oldFromRequest($request, self::FIELDS), ['_global' => $e->getMessage()], $days, null, 422);
        }

        Audit::log('service.created', 'services', $id, null, $data + ['days' => $days]);
        Session::flash('success', sprintf('Le service « %s » a été créé. Vous pouvez maintenant générer ses départs.', $data['name']));
        return Response::redirect(sprintf('/services/%d', $id));
    }

    public function edit(Request $request, int $id): Response
    {
        $service = (new ServiceRepository())->findWithDays($id);
        $old = $this->oldFromRow($service, self::FIELDS);
        $old['departure_time'] = substr((string) $service['departure_time'], 0, 5);

        return $this->form('edit', $old, [], $service['days'], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo    = new ServiceRepository();
        $service = $repo->findWithDays($id);
        $days    = $this->days($request);
        [$data, $errors] = $this->validate($request, self::RULES, $days);

        if ($errors !== []) {
            return $this->form('edit', $this->oldFromRequest($request, self::FIELDS), $errors, $days, $id, 422);
        }

        try {
            $repo->updateService($id, $data, $days);
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $this->oldFromRequest($request, self::FIELDS), ['_global' => $e->getMessage()], $days, $id, 422);
        }

        Audit::log('service.updated', 'services', $id, array_intersect_key($service, $data) + ['days' => $service['days']], $data + ['days' => $days]);
        Session::flash('success', sprintf('Le service « %s » a été modifié.', $data['name']));
        return Response::redirect(sprintf('/services/%d', $id));
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo    = new ServiceRepository();
        $service = $repo->findOrFail($id);

        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer ce service.', sprintf('/services/%d/modifier', $id));
        }

        $repo->delete($id);

        Audit::log('service.deleted', 'services', $id, array_intersect_key($service, array_flip(['name', 'route_id'])), null);
        Session::flash('success', sprintf('Le service « %s » a été supprimé. Les départs déjà générés restent planifiés.', $service['name']));
        return Response::redirect('/services');
    }

    /** Génère les départs du service entre deux dates (relançable sans doublon). */
    public function generate(Request $request, int $id): Response
    {
        $service = (new ServiceRepository())->findOrFail($id);

        $check  = Validator::make($request->all(), ['date_from' => 'required|date', 'date_to' => 'required|date'], self::LABELS);
        $errors = $check->errors();
        $old    = $this->oldFromRequest($request, ['date_from', 'date_to']);
        if ($errors !== []) {
            return $this->showPage($id, $errors, $old, 422);
        }

        $v = $check->validated();
        try {
            $result = (new DepartureRepository())->generateFromService($id, (string) $v['date_from'], (string) $v['date_to']);
        } catch (BusinessRuleException $e) {
            return $this->showPage($id, ['_global' => $e->getMessage()], $old, 422);
        }

        Audit::log('service.departures_generated', 'services', $id, null, [
            'from' => $v['date_from'], 'to' => $v['date_to'], 'created' => $result['created'], 'skipped' => $result['skipped'],
        ]);
        Session::flash('success', sprintf(
            '%d départ(s) créé(s), %d déjà existant(s) ignoré(s).',
            $result['created'],
            $result['skipped']
        ));

        if (Auth::can('departures.view')) {
            return Response::redirect('/departs?' . http_build_query([
                'date_from' => $v['date_from'], 'date_to' => $v['date_to'], 'route_id' => (int) $service['route_id'],
            ]));
        }
        return Response::redirect(sprintf('/services/%d', $id));
    }

    // ------------------------------------------------------------------ outils

    /** @return list<int> jours cochés (1 à 7) */
    private function days(Request $request): array
    {
        $raw  = $request->input('days');
        $days = [];
        foreach (is_array($raw) ? $raw : [] as $d) {
            if (is_scalar($d) && ctype_digit((string) $d)) {
                $days[(int) $d] = (int) $d;
            }
        }
        ksort($days);
        return array_values($days);
    }

    /**
     * @param array<string, string> $rules
     * @param list<int>             $days
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(Request $request, array $rules, array $days): array
    {
        $check  = Validator::make($request->all(), $rules, self::LABELS);
        $errors = $check->errors();
        $v      = $check->validated();

        if ($days === []) {
            $errors['days'] = 'Choisissez au moins un jour de circulation.';
        }
        if (!isset($errors['valid_from']) && !isset($errors['valid_to'])
            && ($v['valid_to'] ?? null) !== null && $v['valid_to'] < $v['valid_from']) {
            $errors['valid_to'] = 'La fin de validité ne peut pas précéder le début.';
        }

        $data = [
            'name'           => $v['name'] ?? null,
            'departure_time' => $v['departure_time'] ?? null,
            'valid_from'     => $v['valid_from'] ?? null,
            'valid_to'       => $v['valid_to'] ?? null,
            'is_active'      => !empty($v['is_active']) ? 1 : 0,
        ];
        if (isset($rules['route_id'])) {
            $data['route_id'] = $v['route_id'] ?? null;
        }
        return [$data, $errors];
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create'   => Auth::can('services.create'),
            'edit'     => Auth::can('services.edit'),
            'delete'   => Auth::can('services.delete'),
            'generate' => Auth::can('departures.create'),
        ];
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $old
     */
    private function showPage(int $id, array $errors, array $old, int $status = 200): Response
    {
        $service = (new ServiceRepository())->findWithDays($id);
        $route   = (new RouteRepository())->findOrFail((int) $service['route_id']);
        $today   = $this->today();

        return Response::html(View::render('services/show', [
            'title'    => 'Service',
            'user'     => Auth::user(),
            'service'  => $service,
            'route'    => $route,
            'weekdays' => self::WEEKDAYS,
            'errors'   => $errors,
            'old'      => $old + [
                'date_from' => $today,
                'date_to'   => (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d'),
            ],
            'can'      => $this->can(),
        ]), $status);
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     * @param list<int>             $days
     */
    private function form(string $mode, array $old, array $errors, array $days, ?int $id, int $status = 200): Response
    {
        $route = null;
        if ($mode === 'edit' && $id !== null) {
            $service = (new ServiceRepository())->findOrFail($id);
            $route   = (new RouteRepository())->findOrFail((int) $service['route_id']);
        }

        return Response::html(View::render('services/form', [
            'title'    => $mode === 'create' ? 'Nouveau service' : 'Modifier le service',
            'user'     => Auth::user(),
            'mode'     => $mode,
            'id'       => $id,
            'old'      => $old,
            'errors'   => $errors,
            'days'     => $days,
            'weekdays' => self::WEEKDAYS,
            'routes'   => (new RouteRepository())->all([], 'code ASC'),
            'route'    => $route,
            'can'      => $this->can(),
        ]), $status);
    }
}
