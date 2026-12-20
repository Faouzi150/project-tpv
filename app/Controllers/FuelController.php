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
use App\Repositories\BusRepository;
use App\Repositories\DriverRepository;
use App\Repositories\FuelLogRepository;
use DateTimeImmutable;

/**
 * Pleins de carburant.
 *  - fuel.view / fuel.create / fuel.edit / fuel.delete : gestion complète, chauffeur au choix ;
 *  - fuel.create_own (chauffeur) : saisie de SES pleins uniquement ; le chauffeur est celui du compte connecté,
 *    déterminé côté serveur (la valeur envoyée par le formulaire est ignorée).
 * Le kilométrage saisi met à jour celui du bus ; les montants sont en DZD.
 */
final class FuelController
{
    use ParcHelpers;

    private const DATETIME = 'regex:/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}$/';

    private const FIELDS = ['bus_id', 'driver_id', 'filled_at', 'liters', 'unit_price', 'total_amount', 'mileage_km', 'station'];

    private const LABELS = [
        'bus_id' => 'Le bus', 'driver_id' => 'Le chauffeur', 'filled_at' => 'La date du plein', 'liters' => 'Les litres',
        'unit_price' => 'Le prix unitaire', 'total_amount' => 'Le montant total', 'mileage_km' => 'Le kilométrage', 'station' => 'La station',
    ];

    private const CODE_FIELDS = ['FUEL_TOTAL_MISMATCH' => 'total_amount', 'MILEAGE_DECREASE' => 'mileage_km', 'FUEL_DATE_FUTURE' => 'filled_at'];

    public function index(Request $request): Response
    {
        $from = $this->validDate($this->text($request->query('date_from'))) ?? (new DateTimeImmutable($this->today()))->modify('-30 days')->format('Y-m-d');
        $to   = $this->validDate($this->text($request->query('date_to'))) ?? $this->today();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $filters = [
            'bus_id'    => $this->text($request->query('bus_id')),
            'driver_id' => $this->text($request->query('driver_id')),
            'date_from' => $from,
            'date_to'   => $to,
        ];
        $page = max(1, (int) $this->text($request->query('page', '1')));
        $repo = new FuelLogRepository();

        $result = $repo->search($filters, $page, 25);
        foreach ($result['items'] as $i => $f) {
            $result['items'][$i]['filled_local'] = $repo->toLocal($f['filled_at']);
        }
        $busId = (int) $filters['bus_id'];

        return Response::html(View::render('fuel/index', [
            'title'   => 'Carburant - Parc',
            'user'    => Auth::user(),
            'result'  => $result,
            'filters' => $filters,
            'summary' => $repo->summary($busId > 0 ? $busId : null, $from, $to),
            'busSelected' => $busId > 0,
            'buses'   => $this->busOptions(),
            'drivers' => $this->driverOptions(),
            'can'     => $this->can(),
        ]));
    }

    public function create(Request $request): Response
    {
        $own = $this->ownDriver();
        return $this->form('create', [
            'bus_id'    => $this->text($request->query('bus_id')),
            'filled_at' => $this->nowLocalInput(),
        ], [], null, $own);
    }

    public function store(Request $request): Response
    {
        $own   = $this->ownDriver();
        $repo  = new FuelLogRepository();
        $check = Validator::make($request->all(), $this->rules(), self::LABELS);
        $old   = $this->oldFromRequest($request, self::FIELDS);
        $errors = $check->errors();
        $filledAt = $this->toUtcField($repo, $check->validated(), 'filled_at', $errors);
        if ($errors !== []) {
            return $this->form('create', $old, $errors, null, $own, 422);
        }

        $v = $check->validated();
        try {
            $id = $repo->record($this->data($v, $filledAt, $own), Auth::id());   // auteur de la dépense générée (Lot 7)
        } catch (BusinessRuleException $e) {
            return $this->form('create', $old, $this->ruleErrors($e, self::CODE_FIELDS), null, $own, 422);
        }

        Audit::log('fuel.recorded', 'fuel_logs', $id, null, $v + ['own' => $own !== null]);
        Session::flash('success', 'Le plein a été enregistré.');
        return Response::redirect(Auth::can('fuel.view') ? '/carburant' : '/carburant/nouveau');
    }

    public function edit(Request $request, int $id): Response
    {
        $repo = new FuelLogRepository();
        $row  = $repo->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($row, self::FIELDS) + ['filled_at' => $this->datetimeInput($row['filled_at'])], [], $id, null);
    }

    public function update(Request $request, int $id): Response
    {
        $repo  = new FuelLogRepository();
        $row   = $repo->findOrFail($id);
        $rules = $this->rules();
        unset($rules['bus_id']);
        $check = Validator::make($request->all(), $rules, self::LABELS);
        $old   = $this->oldFromRequest($request, self::FIELDS);
        $errors = $check->errors();
        $filledAt = $this->toUtcField($repo, $check->validated(), 'filled_at', $errors);
        if ($errors !== []) {
            return $this->form('edit', $old, $errors, $id, null, 422);
        }

        $v = $check->validated();
        $data = $this->data($v + ['bus_id' => (int) $row['bus_id']], $filledAt, null);
        unset($data['bus_id']);
        try {
            $repo->update($id, $data, Auth::id());   // resynchronisation de la dépense générée (Lot 7)
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $old, $this->ruleErrors($e, self::CODE_FIELDS), $id, null, 422);
        }

        Audit::log('fuel.updated', 'fuel_logs', $id, array_intersect_key($row, $v), $v);
        Session::flash('success', 'Le plein a été modifié.');
        return Response::redirect('/carburant');
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new FuelLogRepository();
        $row  = $repo->findOrFail($id);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer ce plein.', sprintf('/carburant/%d/modifier', $id));
        }

        $repo->delete($id);
        Audit::log('fuel.deleted', 'fuel_logs', $id, array_intersect_key($row, array_flip(['bus_id', 'filled_at', 'liters', 'total_amount'])), null);
        Session::flash('success', 'Le plein a été supprimé.');
        return Response::redirect('/carburant');
    }

    // ------------------------------------------------------------------ outils

    /**
     * Chauffeur imposé quand l'utilisateur n'a que fuel.create_own ; null pour un gestionnaire (fuel.create).
     *
     * @return array<string, mixed>|null
     * @throws ForbiddenException compte non rattaché à un chauffeur
     */
    private function ownDriver(): ?array
    {
        if (Auth::can('fuel.create')) {
            return null;
        }
        $driverId = $this->ownDriverId();
        $driver   = $driverId !== null ? (new DriverRepository())->find($driverId) : null;
        if ($driver === null) {
            throw new ForbiddenException('Votre compte n\'est lié à aucun chauffeur : demandez à votre responsable de le rattacher à votre fiche.');
        }
        return $driver;
    }

    /** @return array<string, string> */
    private function rules(): array
    {
        return [
            'bus_id'       => 'required|int|min:1',
            'driver_id'    => 'nullable|int|min:1',
            'filled_at'    => 'required|' . self::DATETIME,
            'liters'       => 'required|decimal|min:0.01|max:99999999.99',
            'unit_price'   => 'nullable|decimal|min:0|max:9999999.999',
            'total_amount' => 'nullable|decimal|min:0|max:9999999999.99',
            'mileage_km'   => 'nullable|int|min:0',
            'station'      => 'nullable|string|max:150',
        ];
    }

    /**
     * @param array<string, mixed>  $v
     * @param array<string, string> $errors
     */
    private function toUtcField(FuelLogRepository $repo, array $v, string $field, array &$errors): ?string
    {
        if (isset($errors[$field]) || ($v[$field] ?? null) === null) {
            return null;
        }
        try {
            return $repo->toUtc((string) $v[$field]);
        } catch (BusinessRuleException $e) {
            $errors[$field] = $e->getMessage();
            return null;
        }
    }

    /**
     * @param array<string, mixed>      $v
     * @param array<string, mixed>|null $own chauffeur imposé (droit fuel.create_own)
     * @return array<string, mixed>
     */
    private function data(array $v, ?string $filledAt, ?array $own): array
    {
        $driverId = $own !== null ? (int) $own['id'] : (int) ($v['driver_id'] ?? 0);   // jamais la valeur envoyée en mode « own »

        return [
            'bus_id'       => (int) $v['bus_id'],
            'driver_id'    => $driverId > 0 ? $driverId : null,
            'filled_at'    => $filledAt,
            'liters'       => $v['liters'],
            'unit_price'   => $v['unit_price'] ?? null,
            'total_amount' => $v['total_amount'] ?? null,
            'mileage_km'   => $v['mileage_km'] ?? null,
            'station'      => $v['station'] ?? null,
        ];
    }

    private function validDate(string $value): ?string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return ($d !== false && $d->format('Y-m-d') === $value) ? $value : null;
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return ['view' => Auth::can('fuel.view'), 'create' => Auth::can('fuel.create'), 'edit' => Auth::can('fuel.edit'), 'delete' => Auth::can('fuel.delete')];
    }

    /**
     * @param array<string, string>     $old
     * @param array<string, string>     $errors
     * @param array<string, mixed>|null $own
     */
    private function form(string $mode, array $old, array $errors, ?int $id, ?array $own, int $status = 200): Response
    {
        $busLabel = '';
        if ($mode === 'edit' && $id !== null) {
            $busId    = (int) (new FuelLogRepository())->findOrFail($id)['bus_id'];
            $busLabel = (string) ((new BusRepository())->find($busId)['plate_number'] ?? '');
        }

        return Response::html(View::render('fuel/form', [
            'title'    => $mode === 'create' ? 'Nouveau plein' : 'Modifier le plein',
            'user'     => Auth::user(),
            'mode'     => $mode,
            'id'       => $id,
            'old'      => $old,
            'errors'   => $errors,
            'buses'    => $this->busOptions(),
            'drivers'  => $own === null ? $this->driverOptions() : [],
            'own'      => $own,
            'busLabel' => $busLabel,
            'can'      => $this->can(),
        ]), $status);
    }
}
