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
use App\Repositories\BusRepository;
use App\Repositories\TechnicalInspectionRepository;
use DateTimeImmutable;

/** Contrôles techniques des bus (liste, ajout, modification, suppression logique). */
final class InspectionController
{
    use ParcHelpers;

    public const RESULT_LABELS = ['passed' => 'Favorable', 'passed_with_remarks' => 'Favorable avec remarques', 'failed' => 'Défavorable'];

    private const FIELDS = ['bus_id', 'inspected_on', 'next_due_on', 'result', 'center', 'cost'];

    private const RULES = [
        'inspected_on' => 'required|date',
        'next_due_on'  => 'required|date',
        'result'       => 'required|in:passed,passed_with_remarks,failed',
        'center'       => 'nullable|string|max:150',
        'cost'         => 'nullable|decimal|min:0|max:9999999999.99',
    ];

    private const LABELS = [
        'bus_id' => 'Le bus', 'inspected_on' => 'La date du contrôle', 'next_due_on' => 'La prochaine échéance',
        'result' => 'Le résultat', 'center' => 'Le centre', 'cost' => 'Le coût',
    ];

    public function index(Request $request): Response
    {
        $filters = [
            'bus_id'     => $this->text($request->query('bus_id')),
            'result'     => $this->text($request->query('result')),
            'q'          => $this->text($request->query('q')),
            'due_before' => $this->text($request->query('due_before')),
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = (new TechnicalInspectionRepository())->search($filters, $page, 20);
        foreach ($result['items'] as $i => $c) {
            $result['items'][$i]['days_left'] = $this->daysLeft($c['next_due_on']);
        }

        return Response::html(View::render('inspections/index', [
            'title'        => 'Contrôles techniques - Conformité',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'buses'        => $this->busOptions(),
            'resultLabels' => self::RESULT_LABELS,
            'soon'         => (new DateTimeImmutable($this->today()))->modify('+30 days')->format('Y-m-d'),
            'can'          => $this->can(),
        ]));
    }

    public function create(Request $request): Response
    {
        return $this->form('create', ['bus_id' => $this->text($request->query('bus_id')), 'inspected_on' => $this->today(), 'result' => 'passed'], [], null);
    }

    public function store(Request $request): Response
    {
        $check = Validator::make($request->all(), self::RULES + ['bus_id' => 'required|int|min:1'], self::LABELS);
        $old   = $this->oldFromRequest($request, self::FIELDS);
        if ($check->fails()) {
            return $this->form('create', $old, $check->errors(), null, 422);
        }

        $v = $check->validated();
        try {
            $id = (new TechnicalInspectionRepository())->create($this->data($v) + ['bus_id' => (int) $v['bus_id']]);
        } catch (BusinessRuleException $e) {
            return $this->form('create', $old, $this->ruleErrors($e), null, 422);
        }

        Audit::log('inspection.created', 'technical_inspections', $id, null, $v);
        Session::flash('success', 'Le contrôle technique a été enregistré.');
        return Response::redirect('/controles-techniques');
    }

    public function edit(Request $request, int $id): Response
    {
        $row = (new TechnicalInspectionRepository())->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($row, self::FIELDS), [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo = new TechnicalInspectionRepository();
        $row  = $repo->findOrFail($id);
        $check = Validator::make($request->all(), self::RULES, self::LABELS);
        $old   = $this->oldFromRequest($request, self::FIELDS);
        if ($check->fails()) {
            return $this->form('edit', $old, $check->errors(), $id, 422);
        }

        $v = $check->validated();
        try {
            $repo->update($id, $this->data($v));
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $old, $this->ruleErrors($e), $id, 422);
        }

        Audit::log('inspection.updated', 'technical_inspections', $id, array_intersect_key($row, $v), $v);
        Session::flash('success', 'Le contrôle technique a été modifié.');
        return Response::redirect('/controles-techniques');
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new TechnicalInspectionRepository();
        $row  = $repo->findOrFail($id);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer ce contrôle.', sprintf('/controles-techniques/%d/modifier', $id));
        }

        $repo->delete($id);
        Audit::log('inspection.deleted', 'technical_inspections', $id, array_intersect_key($row, array_flip(['bus_id', 'inspected_on', 'next_due_on', 'result'])), null);
        Session::flash('success', 'Le contrôle technique a été supprimé.');
        return Response::redirect('/controles-techniques');
    }

    /**
     * @param array<string, mixed> $v
     * @return array<string, mixed>
     */
    private function data(array $v): array
    {
        return [
            'inspected_on' => $v['inspected_on'],
            'next_due_on'  => $v['next_due_on'],
            'result'       => $v['result'],
            'center'       => $v['center'] ?? null,
            'cost'         => $v['cost'] ?? null,
        ];
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return ['create' => Auth::can('compliance.create'), 'edit' => Auth::can('compliance.edit'), 'delete' => Auth::can('compliance.delete')];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(string $mode, array $old, array $errors, ?int $id, int $status = 200): Response
    {
        $busLabel = '';
        if ($mode === 'edit' && $id !== null) {
            $busId    = (int) (new TechnicalInspectionRepository())->findOrFail($id)['bus_id'];
            $busLabel = (string) ((new BusRepository())->find($busId)['plate_number'] ?? '');
        }

        return Response::html(View::render('inspections/form', [
            'title'        => $mode === 'create' ? 'Nouveau contrôle technique' : 'Modifier le contrôle technique',
            'user'         => Auth::user(),
            'mode'         => $mode,
            'id'           => $id,
            'old'          => $old,
            'errors'       => $errors,
            'buses'        => $this->busOptions(),
            'busLabel'     => $busLabel,
            'resultLabels' => self::RESULT_LABELS,
            'documents'    => $id !== null ? $this->documentsOf('inspection', $id) : [],
            'can'          => $this->can() + ['upload' => Auth::can('documents.create')],
        ]), $status);
    }
}
