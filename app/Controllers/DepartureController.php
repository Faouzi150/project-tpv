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
use App\Repositories\BusRepository;
use App\Repositories\DepartureRepository;
use App\Repositories\DriverRepository;
use App\Repositories\RouteRepository;
use App\Services\DepartureService;

/**
 * Départs : planning, création ponctuelle, affectation du bus et des chauffeurs, replanification,
 * démarrage, fin, annulation, suppression.
 *
 * Les erreurs de formulaire et les conflits d'affectation ré-affichent la page avec un code 422 et un
 * message en français ; les actions simples (démarrer, annuler, désaffecter, supprimer) utilisent un
 * message flash puis une redirection.
 */
final class DepartureController
{
    use ExploitationHelpers;

    public const STATUS_LABELS = [
        'planned' => 'Planifié', 'assigned' => 'Affecté', 'in_progress' => 'En cours',
        'completed' => 'Terminé', 'cancelled' => 'Annulé',
    ];

    public function index(Request $request): Response
    {
        $dateFrom = $request->query('date_from');
        $filters  = [
            'date_from'  => $dateFrom === null ? $this->today() : $this->text($dateFrom),   // par défaut : à partir d'aujourd'hui
            'date_to'    => $this->text($request->query('date_to')),
            'status'     => $this->text($request->query('status')),
            'route_id'   => $this->text($request->query('route_id')),
            'unassigned' => $this->text($request->query('unassigned')) === '1' ? '1' : '',
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = (new DepartureRepository())->search($filters, $page, 25);

        foreach ($result['items'] as $i => $d) {
            $result['items'][$i]['day_label']   = $this->toLocal($d['scheduled_departure_at'], 'd/m/Y');
            $result['items'][$i]['start_local'] = $this->toLocal($d['scheduled_departure_at'], 'H:i');
            $result['items'][$i]['end_local']   = $this->toLocal($d['scheduled_arrival_at'], 'H:i');
        }

        return Response::html(View::render('departures/index', [
            'title'        => 'Départs - Exploitation',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'routes'       => (new RouteRepository())->all([], 'code ASC'),
            'statusLabels' => self::STATUS_LABELS,
            'can'          => $this->can(),
        ]));
    }

    public function show(Request $request, int $id): Response
    {
        return $this->page($id, [], []);
    }

    public function create(Request $request): Response
    {
        return $this->form([], [], null);
    }

    public function store(Request $request): Response
    {
        $check = Validator::make($request->all(), [
            'route_id'       => 'required|int|min:1',
            'service_date'   => 'required|date',
            'departure_time' => 'required|time',
            'duration_min'   => 'nullable|int|min:1|max:1440',
            'notes'          => 'nullable|string|max:1000',
        ], [
            'route_id' => 'La ligne', 'service_date' => 'La date', 'departure_time' => 'L\'heure de départ',
            'duration_min' => 'La durée', 'notes' => 'Les notes',
        ]);
        $old = $this->oldFromRequest($request, ['route_id', 'service_date', 'departure_time', 'duration_min', 'notes']);

        if ($check->fails()) {
            return $this->form($old, $check->errors(), null, 422);
        }

        $v = $check->validated();
        try {
            $id = (new DepartureRepository())->createOneOff(
                (int) $v['route_id'],
                (string) $v['service_date'],
                (string) $v['departure_time'],
                $v['duration_min'] !== null ? (int) $v['duration_min'] : null,
                $v['notes']
            );
        } catch (BusinessRuleException $e) {
            return $this->form($old, ['_global' => $e->getMessage()], null, 422);
        }

        Audit::log('departure.created', 'departures', $id, null, $v);
        Session::flash('success', 'Le départ a été créé. Affectez-lui maintenant un bus et un chauffeur.');
        return Response::redirect(sprintf('/departs/%d', $id));
    }

    /** Affecte le bus, le chauffeur principal et les renforts (remplace une affectation existante). */
    public function assign(Request $request, int $id): Response
    {
        $busId   = (int) $this->scalar($request->input('bus_id'));
        $primary = (int) $this->scalar($request->input('primary_driver_id'));
        $relief  = $this->ids($request->input('relief_driver_ids'));
        $old     = ['bus_id' => (string) $busId, 'primary_driver_id' => (string) $primary, 'relief' => $relief];

        $errors = [];
        if ($busId <= 0) {
            $errors['bus_id'] = 'Choisissez un bus.';
        }
        if ($primary <= 0) {
            $errors['primary_driver_id'] = 'Choisissez le chauffeur principal.';
        }
        if ($errors !== []) {
            return $this->page($id, $errors, $old, 422);
        }

        try {
            $this->service()->assign($id, $busId, $primary, $relief);
        } catch (BusinessRuleException $e) {       // inclut ScheduleConflictException
            return $this->page($id, ['_global' => $e->getMessage()], $old, 422);
        }

        Session::flash('success', 'Le départ est affecté : bus et équipage enregistrés.');
        return Response::redirect(sprintf('/departs/%d', $id));
    }

    public function unassign(Request $request, int $id): Response
    {
        try {
            $this->service()->unassign($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), sprintf('/departs/%d', $id));
        }

        Session::flash('success', 'Le départ a été désaffecté : il est de nouveau planifié, sans bus ni équipage.');
        return Response::redirect(sprintf('/departs/%d', $id));
    }

    public function reschedule(Request $request, int $id): Response
    {
        $check = Validator::make($request->all(), ['service_date' => 'required|date', 'departure_time' => 'required|time'], [
            'service_date' => 'La date', 'departure_time' => 'L\'heure de départ',
        ]);
        $old = $this->oldFromRequest($request, ['service_date', 'departure_time']);
        if ($check->fails()) {
            return $this->page($id, $check->errors(), $old, 422);
        }

        $v = $check->validated();
        try {
            $this->service()->reschedule($id, (string) $v['service_date'], (string) $v['departure_time']);
        } catch (BusinessRuleException $e) {
            return $this->page($id, ['_global' => $e->getMessage()], $old, 422);
        }

        Session::flash('success', 'Le départ a été replanifié.');
        return Response::redirect(sprintf('/departs/%d', $id));
    }

    public function cancel(Request $request, int $id): Response
    {
        $reason = $this->scalar($request->input('reason'));
        $back   = sprintf('/departs/%d', $id);
        if (mb_strlen($reason) > 200) {
            return $this->flashError('Le motif d\'annulation est limité à 200 caractères.', $back);
        }

        try {
            (new DepartureRepository())->cancel($id, $reason !== '' ? $reason : null);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $back);
        }

        Audit::log('departure.cancelled', 'departures', $id, null, ['reason' => $reason]);
        Session::flash('success', 'Le départ a été annulé.');
        return Response::redirect($back);
    }

    public function start(Request $request, int $id): Response
    {
        $back = sprintf('/departs/%d', $id);
        try {
            (new DepartureRepository())->start($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $back);
        }

        Audit::log('departure.started', 'departures', $id, null, null);
        Session::flash('success', 'Le départ est en cours.');
        return Response::redirect($back);
    }

    public function complete(Request $request, int $id): Response
    {
        $check = Validator::make($request->all(), ['passengers_count' => 'nullable|int|min:0|max:65535'], [
            'passengers_count' => 'Le nombre de passagers',
        ]);
        $old = $this->oldFromRequest($request, ['passengers_count']);
        if ($check->fails()) {
            return $this->page($id, $check->errors(), $old, 422);
        }

        $passengers = $check->validated()['passengers_count'];
        try {
            (new DepartureRepository())->complete($id, $passengers !== null ? (int) $passengers : null);
        } catch (BusinessRuleException $e) {
            return $this->page($id, ['_global' => $e->getMessage()], $old, 422);
        }

        Audit::log('departure.completed', 'departures', $id, null, ['passengers_count' => $passengers]);
        Session::flash('success', 'Le départ est terminé.');
        return Response::redirect(sprintf('/departs/%d', $id));
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new DepartureRepository();
        $dep  = $repo->findOrFail($id);
        $back = sprintf('/departs/%d', $id);

        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer ce départ.', $back);
        }

        try {
            $repo->delete($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $back);
        }

        Audit::log('departure.deleted', 'departures', $id, array_intersect_key($dep, array_flip(['route_id', 'service_date', 'status'])), null);
        Session::flash('success', 'Le départ a été supprimé.');
        return Response::redirect('/departs');
    }

    // ------------------------------------------------------------------ outils

    /**
     * Les contrôles de documents du bus (assurance, contrôle technique) sont désactivés pour l'instant :
     * les écrans correspondants arrivent au lot 7. Le permis du chauffeur reste contrôlé.
     */
    private function service(): DepartureService
    {
        return new DepartureService(null, false);
    }

    /** @return list<int> */
    private function ids(mixed $raw): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            if (is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0) {
                $ids[(int) $v] = (int) $v;
            }
        }
        return array_values($ids);
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create' => Auth::can('departures.create'),
            'edit'   => Auth::can('departures.edit'),
            'delete' => Auth::can('departures.delete'),
            'assign' => Auth::can('departures.assign'),
        ];
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed>  $old
     */
    private function page(int $id, array $errors, array $old, int $status = 200): Response
    {
        $deps = new DepartureRepository();
        $dep  = $deps->findDetailed($id);
        $can  = $this->can();

        $dep['start_local']  = $this->toLocal($dep['scheduled_departure_at']);
        $dep['end_local']    = $this->toLocal($dep['scheduled_arrival_at']);
        $dep['actual_start'] = $this->toLocal($dep['actual_departure_at']);
        $dep['actual_end']   = $this->toLocal($dep['actual_arrival_at']);

        $editable = in_array($dep['status'], ['planned', 'assigned'], true);
        $crewIds  = ['primary' => null, 'relief' => []];
        foreach ($dep['crew'] as $c) {
            if ($c['duty'] === 'primary') {
                $crewIds['primary'] = (int) $c['driver_id'];
            } else {
                $crewIds['relief'][] = (int) $c['driver_id'];
            }
        }

        // valeurs par défaut des formulaires : affectation actuelle, horaire actuel
        $defaults = [
            'bus_id'            => $dep['bus_id'] !== null ? (string) $dep['bus_id'] : '',
            'primary_driver_id' => $crewIds['primary'] !== null ? (string) $crewIds['primary'] : '',
            'relief'            => $crewIds['relief'],
            'service_date'      => (string) $dep['service_date'],
            'departure_time'    => $this->toLocal($dep['scheduled_departure_at'], 'H:i'),
            'passengers_count'  => '',
        ];

        $showAssign = $can['assign'] && $editable;

        return Response::html(View::render('departures/show', [
            'title'        => 'Départ',
            'user'         => Auth::user(),
            'dep'          => $dep,
            'statusLabels' => self::STATUS_LABELS,
            'errors'       => $errors,
            'old'          => $old + $defaults,
            'buses'        => $showAssign ? (new BusRepository())->all(['status' => 'active'], 'plate_number ASC') : [],
            'drivers'      => $showAssign ? (new DriverRepository())->all(['status' => 'active'], 'last_name ASC, first_name ASC') : [],
            'editable'     => $editable,
            'can'          => $can,
        ]), $status);
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(array $old, array $errors, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('departures/form', [
            'title'  => 'Nouveau départ',
            'user'   => Auth::user(),
            'old'    => $old,
            'errors' => $errors,
            'routes' => (new RouteRepository())->all(['status' => 'active'], 'code ASC'),
            'today'  => $this->today(),
            'can'    => $this->can(),
        ]), $status);
    }
}
