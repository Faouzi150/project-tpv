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
use App\Repositories\InsurancePolicyRepository;

/** Assurances des bus (liste, ajout, modification, suppression logique). */
final class InsuranceController
{
    use ParcHelpers;

    public const STATUS_LABELS = ['active' => 'Active', 'expired' => 'Expirée', 'cancelled' => 'Annulée'];

    private const FIELDS = ['bus_id', 'insurer', 'policy_number', 'starts_on', 'expires_on', 'premium_amount', 'status'];

    private const RULES = [
        'insurer'        => 'required|string|min:2|max:120',
        'policy_number'  => 'required|string|min:2|max:60',
        'starts_on'      => 'required|date',
        'expires_on'     => 'required|date',
        'premium_amount' => 'nullable|decimal|min:0|max:9999999999.99',
    ];

    private const LABELS = [
        'bus_id' => 'Le bus', 'insurer' => 'L\'assureur', 'policy_number' => 'Le numéro de police', 'starts_on' => 'Le début',
        'expires_on' => 'L\'échéance', 'premium_amount' => 'La prime', 'status' => 'Le statut',
    ];

    private const CODE_FIELDS = ['INSURANCE_DUPLICATE' => 'policy_number'];

    public function index(Request $request): Response
    {
        $filters = [
            'bus_id'         => $this->text($request->query('bus_id')),
            'status'         => $this->text($request->query('status')),
            'q'              => $this->text($request->query('q')),
            'expires_before' => $this->text($request->query('expires_before')),
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = (new InsurancePolicyRepository())->search($filters, $page, 20);
        foreach ($result['items'] as $i => $p) {
            $result['items'][$i]['days_left'] = $this->daysLeft($p['expires_on']);
        }

        return Response::html(View::render('insurances/index', [
            'title'        => 'Assurances - Conformité',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'buses'        => $this->busOptions(),
            'statusLabels' => self::STATUS_LABELS,
            'soon'         => (new \DateTimeImmutable($this->today()))->modify('+30 days')->format('Y-m-d'),
            'can'          => $this->can(),
        ]));
    }

    public function create(Request $request): Response
    {
        return $this->form('create', [
            'bus_id'    => $this->text($request->query('bus_id')),
            'starts_on' => $this->today(),
            'status'    => 'active',
        ], [], null);
    }

    public function store(Request $request): Response
    {
        $check  = Validator::make($request->all(), self::RULES + ['bus_id' => 'required|int|min:1'], self::LABELS);
        $old    = $this->oldFromRequest($request, self::FIELDS);
        if ($check->fails()) {
            return $this->form('create', $old, $check->errors(), null, 422);
        }

        $v = $check->validated();
        try {
            $id = (new InsurancePolicyRepository())->create($this->data($v) + ['bus_id' => (int) $v['bus_id']]);
        } catch (BusinessRuleException $e) {
            return $this->form('create', $old, $this->ruleErrors($e, self::CODE_FIELDS), null, 422);
        }

        Audit::log('insurance.created', 'insurance_policies', $id, null, $v);
        Session::flash('success', sprintf('La police %s a été enregistrée.', $v['policy_number']));
        return Response::redirect('/assurances');
    }

    public function edit(Request $request, int $id): Response
    {
        $policy = (new InsurancePolicyRepository())->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($policy, self::FIELDS), [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo   = new InsurancePolicyRepository();
        $policy = $repo->findOrFail($id);
        $check  = Validator::make($request->all(), self::RULES + ['status' => 'required|in:active,expired,cancelled'], self::LABELS);
        $old    = $this->oldFromRequest($request, self::FIELDS);
        if ($check->fails()) {
            return $this->form('edit', $old, $check->errors(), $id, 422);
        }

        $v = $check->validated();
        try {
            $repo->update($id, $this->data($v) + ['status' => $v['status']]);
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $old, $this->ruleErrors($e, self::CODE_FIELDS), $id, 422);
        }

        Audit::log('insurance.updated', 'insurance_policies', $id, array_intersect_key($policy, $v), $v);
        Session::flash('success', sprintf('La police %s a été modifiée.', $v['policy_number']));
        return Response::redirect('/assurances');
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo   = new InsurancePolicyRepository();
        $policy = $repo->findOrFail($id);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer cette police.', sprintf('/assurances/%d/modifier', $id));
        }

        $repo->delete($id);
        Audit::log('insurance.deleted', 'insurance_policies', $id, array_intersect_key($policy, array_flip(['bus_id', 'insurer', 'policy_number', 'expires_on'])), null);
        Session::flash('success', sprintf('La police %s a été supprimée.', $policy['policy_number']));
        return Response::redirect('/assurances');
    }

    /**
     * @param array<string, mixed> $v
     * @return array<string, mixed>
     */
    private function data(array $v): array
    {
        return [
            'insurer'        => $v['insurer'],
            'policy_number'  => $v['policy_number'],
            'starts_on'      => $v['starts_on'],
            'expires_on'     => $v['expires_on'],
            'premium_amount' => $v['premium_amount'] ?? null,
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
        $busId = $mode === 'edit' && $id !== null ? (int) (new InsurancePolicyRepository())->findOrFail($id)['bus_id'] : 0;

        return Response::html(View::render('insurances/form', [
            'title'        => $mode === 'create' ? 'Nouvelle assurance' : 'Modifier la police',
            'user'         => Auth::user(),
            'mode'         => $mode,
            'id'           => $id,
            'old'          => $old,
            'errors'       => $errors,
            'buses'        => $this->busOptions(),
            'busLabel'     => $busId > 0 ? (string) ((new \App\Repositories\BusRepository())->find($busId)['plate_number'] ?? '') : '',
            'statusLabels' => self::STATUS_LABELS,
            'documents'    => $id !== null ? $this->documentsOf('policy', $id) : [],
            'can'          => $this->can() + ['upload' => Auth::can('documents.create')],
        ]), $status);
    }
}
