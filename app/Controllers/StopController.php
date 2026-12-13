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
use App\Repositories\StopRepository;
use PDOException;

/** Arrêts de l'entreprise courante (liste, ajout, modification, suppression logique). */
final class StopController
{
    use ExploitationHelpers;

    private const RULES = [
        'name'      => 'required|string|min:2|max:120',
        'city'      => 'required|string|min:2|max:80',
        'address'   => 'nullable|string|max:255',
        'latitude'  => 'nullable|decimal|min:-90|max:90',
        'longitude' => 'nullable|decimal|min:-180|max:180',
    ];

    private const LABELS = [
        'name'      => 'Le nom de l\'arrêt',
        'city'      => 'La ville',
        'address'   => 'L\'adresse',
        'latitude'  => 'La latitude',
        'longitude' => 'La longitude',
    ];

    private const DUPLICATE = 'Un arrêt portant ce nom existe déjà dans cette ville.';

    public function index(Request $request): Response
    {
        $filters = ['q' => $this->text($request->query('q')), 'city' => $this->text($request->query('city'))];
        $page    = max(1, (int) $this->text($request->query('page', '1')));

        return Response::html(View::render('stops/index', [
            'title'   => 'Arrêts - Réseau',
            'user'    => Auth::user(),
            'result'  => (new StopRepository())->search($filters, $page, 20),
            'filters' => $filters,
            'can'     => $this->can(),
        ]));
    }

    public function create(Request $request): Response
    {
        return $this->form('create', [], [], null);
    }

    public function store(Request $request): Response
    {
        $repo = new StopRepository();
        [$data, $errors] = $this->validate($request, null, $repo);

        if ($errors !== []) {
            return $this->form('create', $this->oldFromRequest($request, array_keys(self::RULES)), $errors, null, 422);
        }

        try {
            $id = $repo->insert($data);
        } catch (PDOException $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
            return $this->form('create', $this->oldFromRequest($request, array_keys(self::RULES)), ['name' => self::DUPLICATE], null, 422);
        }

        Audit::log('stop.created', 'stops', $id, null, $data);
        Session::flash('success', sprintf('L\'arrêt « %s » a été ajouté.', $data['name']));
        return Response::redirect('/arrets');
    }

    public function edit(Request $request, int $id): Response
    {
        $stop = (new StopRepository())->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($stop, array_keys(self::RULES)), [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo = new StopRepository();
        $stop = $repo->findOrFail($id);
        [$data, $errors] = $this->validate($request, $id, $repo);

        if ($errors !== []) {
            return $this->form('edit', $this->oldFromRequest($request, array_keys(self::RULES)), $errors, $id, 422);
        }

        try {
            $repo->update($id, $data);
        } catch (PDOException $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
            return $this->form('edit', $this->oldFromRequest($request, array_keys(self::RULES)), ['name' => self::DUPLICATE], $id, 422);
        }

        Audit::log('stop.updated', 'stops', $id, array_intersect_key($stop, $data), $data);
        Session::flash('success', sprintf('L\'arrêt « %s » a été modifié.', $data['name']));
        return Response::redirect('/arrets');
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new StopRepository();
        $stop = $repo->findOrFail($id);
        $back = sprintf('/arrets/%d/modifier', $id);

        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer cet arrêt.', $back);
        }

        try {
            $repo->delete($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $back);
        }

        Audit::log('stop.deleted', 'stops', $id, array_intersect_key($stop, array_flip(['name', 'city'])), null);
        Session::flash('success', sprintf('L\'arrêt « %s » a été supprimé.', $stop['name']));
        return Response::redirect('/arrets');
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(Request $request, ?int $excludeId, StopRepository $repo): array
    {
        $check  = Validator::make($request->all(), self::RULES, self::LABELS);
        $errors = $check->errors();
        $v      = $check->validated();

        if (!isset($errors['name']) && !isset($errors['city'])
            && $repo->findByNameCity((string) $v['name'], (string) $v['city'], $excludeId) !== null) {
            $errors['name'] = self::DUPLICATE;
        }
        if (!isset($errors['latitude']) && !isset($errors['longitude'])
            && (($v['latitude'] ?? null) === null) !== (($v['longitude'] ?? null) === null)) {
            $errors['longitude'] = 'Renseignez la latitude et la longitude ensemble, ou aucune des deux.';
        }

        $data = [
            'name'      => $v['name'] ?? null,
            'city'      => $v['city'] ?? null,
            'address'   => $v['address'] ?? null,
            'latitude'  => $v['latitude'] ?? null,
            'longitude' => $v['longitude'] ?? null,
        ];
        return [$data, $errors];
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create' => Auth::can('network.create'),
            'edit'   => Auth::can('network.edit'),
            'delete' => Auth::can('network.delete'),
        ];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(string $mode, array $old, array $errors, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('stops/form', [
            'title'  => $mode === 'create' ? 'Nouvel arrêt' : 'Modifier l\'arrêt',
            'user'   => Auth::user(),
            'mode'   => $mode,
            'id'     => $id,
            'old'    => $old,
            'errors' => $errors,
            'can'    => $this->can(),
        ]), $status);
    }
}
