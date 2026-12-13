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
use App\Repositories\RouteRepository;
use App\Repositories\ServiceRepository;
use App\Repositories\StopRepository;
use PDOException;

/** Lignes de l'entreprise courante et édition ordonnée de leurs arrêts (route_stops). */
final class RouteController
{
    use ExploitationHelpers;

    public const STATUS_LABELS = ['draft' => 'Brouillon', 'active' => 'Active', 'inactive' => 'Inactive'];

    private const FIELDS = ['code', 'name', 'distance_km', 'duration_min', 'status'];

    private const RULES = [
        'code'         => 'required|string|min:1|max:30',
        'name'         => 'required|string|min:2|max:150',
        'distance_km'  => 'required|decimal|min:0.01|max:999999.99',
        'duration_min' => 'required|int|min:1|max:65535',
    ];

    private const LABELS = [
        'code'         => 'Le code de la ligne',
        'name'         => 'Le nom de la ligne',
        'distance_km'  => 'La distance',
        'duration_min' => 'La durée',
        'status'       => 'Le statut',
    ];

    private const DUPLICATE = 'Ce code de ligne est déjà utilisé.';

    /** Lignes vides proposées en plus de l'itinéraire existant dans l'éditeur d'arrêts. */
    private const SPARE_ROWS = 3;

    public function index(Request $request): Response
    {
        $filters = ['q' => $this->text($request->query('q')), 'status' => $this->text($request->query('status'))];
        $page    = max(1, (int) $this->text($request->query('page', '1')));

        return Response::html(View::render('routes/index', [
            'title'        => 'Lignes - Réseau',
            'user'         => Auth::user(),
            'result'       => (new RouteRepository())->search($filters, $page, 20),
            'filters'      => $filters,
            'statusLabels' => self::STATUS_LABELS,
            'can'          => $this->can(),
        ]));
    }

    public function show(Request $request, int $id): Response
    {
        $repo = new RouteRepository();

        return Response::html(View::render('routes/show', [
            'title'        => 'Ligne',
            'user'         => Auth::user(),
            'route'        => $repo->findOrFail($id),
            'stops'        => $repo->stops($id),
            'services'     => Auth::can('services.view') ? (new ServiceRepository())->search(['route_id' => $id], 1, 50)['items'] : [],
            'statusLabels' => self::STATUS_LABELS,
            'can'          => $this->can(),
        ]));
    }

    public function create(Request $request): Response
    {
        return $this->form('create', [], [], null);
    }

    public function store(Request $request): Response
    {
        $repo = new RouteRepository();
        [$data, $errors] = $this->validate($request, null, $repo);

        if ($errors !== []) {
            return $this->form('create', $this->oldFromRequest($request, self::FIELDS), $errors, null, 422);
        }

        try {
            $id = $repo->create($data);
        } catch (PDOException $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
            return $this->form('create', $this->oldFromRequest($request, self::FIELDS), ['code' => self::DUPLICATE], null, 422);
        }

        Audit::log('route.created', 'routes', $id, null, $data);
        Session::flash('success', sprintf('La ligne %s a été créée en brouillon : ajoutez ses arrêts pour pouvoir l\'activer.', $data['code']));
        return Response::redirect(sprintf('/lignes/%d/arrets', $id));
    }

    public function edit(Request $request, int $id): Response
    {
        $route = (new RouteRepository())->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($route, self::FIELDS), [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo  = new RouteRepository();
        $route = $repo->findOrFail($id);
        [$data, $errors] = $this->validate($request, $id, $repo);

        if ($errors !== []) {
            return $this->form('edit', $this->oldFromRequest($request, self::FIELDS), $errors, $id, 422);
        }

        try {
            $repo->update($id, $data);
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $this->oldFromRequest($request, self::FIELDS), ['_global' => $e->getMessage()], $id, 422);
        } catch (PDOException $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
            return $this->form('edit', $this->oldFromRequest($request, self::FIELDS), ['code' => self::DUPLICATE], $id, 422);
        }

        Audit::log('route.updated', 'routes', $id, array_intersect_key($route, $data), $data);
        Session::flash('success', sprintf('La ligne %s a été modifiée.', $data['code']));
        return Response::redirect(sprintf('/lignes/%d', $id));
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo  = new RouteRepository();
        $route = $repo->findOrFail($id);
        $back  = sprintf('/lignes/%d/modifier', $id);

        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer cette ligne.', $back);
        }

        try {
            $repo->delete($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $back);
        }

        Audit::log('route.deleted', 'routes', $id, array_intersect_key($route, array_flip(['code', 'name', 'status'])), null);
        Session::flash('success', sprintf('La ligne %s a été supprimée.', $route['code']));
        return Response::redirect('/lignes');
    }

    // ------------------------------------------------------------------ itinéraire (arrêts ordonnés)

    public function editStops(Request $request, int $id): Response
    {
        $repo = new RouteRepository();
        $repo->findOrFail($id);

        $rows = [];
        foreach ($repo->stops($id) as $i => $s) {
            $rows[] = [
                'position'       => (string) ($i + 1),
                'stop_id'        => (string) $s['stop_id'],
                'offset_minutes' => (string) $s['offset_minutes'],
                'distance_km'    => (string) $s['distance_from_start_km'],
            ];
        }
        $wanted = (int) $this->text($request->query('rows', '0'));
        $total  = min(RouteRepository::MAX_STOPS, max($wanted, count($rows) + self::SPARE_ROWS, 5));

        return $this->stopsPage($id, $this->padRows($rows, $total), []);
    }

    public function saveStops(Request $request, int $id): Response
    {
        $repo = new RouteRepository();
        $repo->findOrFail($id);

        $submitted = $request->input('stops');
        $rows = [];
        foreach (is_array($submitted) ? $submitted : [] as $i => $r) {
            if (!is_array($r)) {
                continue;
            }
            $rows[] = [
                'position'       => $this->scalar($r['position'] ?? ''),
                'stop_id'        => $this->scalar($r['stop_id'] ?? ''),
                'offset_minutes' => $this->scalar($r['offset_minutes'] ?? ''),
                'distance_km'    => $this->scalar($r['distance_km'] ?? ''),
            ];
        }
        $rows = array_slice($rows, 0, RouteRepository::MAX_STOPS);

        // lignes remplies, triées par position (à position égale : ordre de saisie)
        $filled = [];
        foreach ($rows as $i => $r) {
            if ($r['stop_id'] !== '') {
                $filled[] = $r + ['_i' => $i];
            }
        }
        usort($filled, static function (array $a, array $b): int {
            $pa = is_numeric($a['position']) ? (float) $a['position'] : (float) ($a['_i'] + 1);
            $pb = is_numeric($b['position']) ? (float) $b['position'] : (float) ($b['_i'] + 1);
            return $pa <=> $pb ?: $a['_i'] <=> $b['_i'];
        });

        try {
            $repo->replaceStops($id, array_map(static fn (array $r): array => [
                'stop_id'                => $r['stop_id'],
                'offset_minutes'         => $r['offset_minutes'],
                'distance_from_start_km' => $r['distance_km'],
            ], $filled));
        } catch (BusinessRuleException $e) {
            return $this->stopsPage($id, $rows, ['_global' => $e->getMessage()], 422);
        }

        Audit::log('route.stops_updated', 'routes', $id, null, ['stops' => array_map(
            static fn (array $r): array => ['stop_id' => (int) $r['stop_id'], 'offset' => $r['offset_minutes'], 'km' => $r['distance_km']],
            $filled
        )]);
        Session::flash('success', 'L\'itinéraire de la ligne a été enregistré.');
        return Response::redirect(sprintf('/lignes/%d', $id));
    }

    // ------------------------------------------------------------------ outils

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(Request $request, ?int $excludeId, RouteRepository $repo): array
    {
        $rules = self::RULES;
        if ($excludeId !== null) {
            $rules['status'] = 'required|in:draft,active,inactive';
        }
        $check  = Validator::make($request->all(), $rules, self::LABELS);
        $errors = $check->errors();
        $v      = $check->validated();

        if (!isset($errors['code']) && $repo->findByCode((string) $v['code'], $excludeId) !== null) {
            $errors['code'] = self::DUPLICATE;
        }

        $data = [
            'code'         => $v['code'] ?? null,
            'name'         => $v['name'] ?? null,
            'distance_km'  => isset($v['distance_km']) ? round((float) $v['distance_km'], 2) : null,
            'duration_min' => $v['duration_min'] ?? null,
        ];
        if ($excludeId !== null) {
            $data['status'] = $v['status'] ?? null;
        }
        return [$data, $errors];
    }

    /**
     * @param list<array<string, string>> $rows
     * @return list<array<string, string>>
     */
    private function padRows(array $rows, int $total): array
    {
        while (count($rows) < $total) {
            $rows[] = ['position' => (string) (count($rows) + 1), 'stop_id' => '', 'offset_minutes' => '', 'distance_km' => ''];
        }
        return $rows;
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string>       $errors
     */
    private function stopsPage(int $id, array $rows, array $errors, int $status = 200): Response
    {
        $route = (new RouteRepository())->findOrFail($id);
        $rows  = $this->padRows($rows, max(count($rows), 2));

        return Response::html(View::render('routes/stops', [
            'title'      => 'Itinéraire de la ligne ' . $route['code'],
            'user'       => Auth::user(),
            'route'      => $route,
            'rows'       => $rows,
            'stopsList'  => (new StopRepository())->all([], 'city ASC, name ASC'),
            'errors'     => $errors,
            'moreRows'   => min(RouteRepository::MAX_STOPS, count($rows) + 5),
            'maxStops'   => RouteRepository::MAX_STOPS,
        ]), $status);
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create'         => Auth::can('network.create'),
            'edit'           => Auth::can('network.edit'),
            'delete'         => Auth::can('network.delete'),
            'createService'  => Auth::can('services.create'),
            'viewService'    => Auth::can('services.view'),
        ];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(string $mode, array $old, array $errors, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('routes/form', [
            'title'        => $mode === 'create' ? 'Nouvelle ligne' : 'Modifier la ligne',
            'user'         => Auth::user(),
            'mode'         => $mode,
            'id'           => $id,
            'old'          => $old,
            'errors'       => $errors,
            'statusLabels' => self::STATUS_LABELS,
            'can'          => $this->can(),
        ]), $status);
    }
}
