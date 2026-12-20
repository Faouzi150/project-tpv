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
use App\Repositories\MaintenanceRepository;

/**
 * Maintenance des bus : planification, démarrage, fin, annulation, suppression.
 * Les dates sont saisies en heure locale de l'entreprise et converties en UTC pour la base.
 * Une maintenance qui bloque le bus l'empêche d'être affecté à un départ (erreur SQL 51012) et ne peut pas être
 * programmée sur un bus déjà engagé sur un départ.
 */
final class MaintenanceController
{
    use ParcHelpers;

    public const TYPE_LABELS   = ['preventive' => 'Préventive (vidange, révision)', 'corrective' => 'Corrective (réparation)'];
    public const STATUS_LABELS = ['planned' => 'Planifiée', 'in_progress' => 'En cours', 'done' => 'Terminée', 'cancelled' => 'Annulée'];

    private const DATETIME = 'regex:/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}$/';

    private const FIELDS = ['bus_id', 'maintenance_type', 'status', 'starts_at', 'ends_at', 'blocks_bus', 'description', 'supplier', 'cost', 'mileage_km'];

    private const LABELS = [
        'bus_id' => 'Le bus', 'maintenance_type' => 'Le type', 'status' => 'Le statut', 'starts_at' => 'Le début', 'ends_at' => 'La fin',
        'description' => 'La description', 'supplier' => 'Le fournisseur', 'cost' => 'Le coût', 'mileage_km' => 'Le kilométrage',
    ];

    public function index(Request $request): Response
    {
        $filters = [
            'bus_id'    => $this->text($request->query('bus_id')),
            'type'      => $this->text($request->query('type')),
            'status'    => $this->text($request->query('status')),
            'blocks'    => $this->text($request->query('blocks')),
            'date_from' => $this->text($request->query('date_from')),
            'date_to'   => $this->text($request->query('date_to')),
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $repo   = new MaintenanceRepository();
        $result = $repo->search($filters, $page, 20);
        foreach ($result['items'] as $i => $m) {
            $result['items'][$i]['start_local'] = $repo->toLocal($m['starts_at']);
            $result['items'][$i]['end_local']   = $repo->toLocal($m['ends_at']);
        }

        return Response::html(View::render('maintenances/index', [
            'title'        => 'Maintenance - Parc',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'buses'        => $this->busOptions(),
            'typeLabels'   => self::TYPE_LABELS,
            'statusLabels' => self::STATUS_LABELS,
            'can'          => $this->can(),
        ]));
    }

    public function show(Request $request, int $id): Response
    {
        return $this->showPage($id, [], []);
    }

    public function create(Request $request): Response
    {
        $type = $this->text($request->query('maintenance_type'));
        return $this->form('create', [
            'bus_id'           => $this->text($request->query('bus_id')),
            'maintenance_type' => in_array($type, ['preventive', 'corrective'], true) ? $type : 'preventive',
            'status'           => 'planned',
            'starts_at'        => $this->nowLocalInput(),
            'blocks_bus'       => '1',
        ], [], null);
    }

    public function store(Request $request): Response
    {
        $repo  = new MaintenanceRepository();
        $rules = $this->rules() + ['bus_id' => 'required|int|min:1', 'status' => 'required|in:planned,in_progress,done'];
        $check = Validator::make($request->all(), $rules, self::LABELS);
        $old   = $this->oldFromRequest($request, self::FIELDS);
        $errors = $check->errors();
        $dates  = $this->dates($repo, $check->validated(), $errors);
        if ($errors !== []) {
            return $this->form('create', $old, $errors, null, 422);
        }

        $v = $check->validated();
        try {
            $id = $repo->schedule($this->data($v, $dates) + ['bus_id' => (int) $v['bus_id'], 'status' => $v['status']], Auth::id());   // auteur de la dépense générée si « terminée » (Lot 7)
        } catch (BusinessRuleException $e) {
            return $this->form('create', $old, $this->ruleErrors($e), null, 422);
        }

        Audit::log('maintenance.created', 'maintenance_records', $id, null, $v);
        Session::flash('success', 'La maintenance a été enregistrée.');
        return Response::redirect(sprintf('/maintenances/%d', $id));
    }

    public function edit(Request $request, int $id): Response
    {
        $repo = new MaintenanceRepository();
        $row  = $repo->findOrFail($id);
        if (!in_array($row['status'], MaintenanceRepository::OPEN, true)) {
            return $this->flashError('Une maintenance terminée ou annulée n\'est plus modifiable.', sprintf('/maintenances/%d', $id));
        }
        return $this->form('edit', $this->oldFromRow($row, self::FIELDS) + [
            'starts_at' => $this->datetimeInput($row['starts_at']), 'ends_at' => $this->datetimeInput($row['ends_at']),
        ], [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo = new MaintenanceRepository();
        $row  = $repo->findOrFail($id);
        $check = Validator::make($request->all(), $this->rules(), self::LABELS);
        $old   = $this->oldFromRequest($request, self::FIELDS);
        $errors = $check->errors();
        $dates  = $this->dates($repo, $check->validated(), $errors);
        if ($errors !== []) {
            return $this->form('edit', $old, $errors, $id, 422);
        }

        $v = $check->validated();
        try {
            $repo->update($id, $this->data($v, $dates), Auth::id());   // resynchronisation de la dépense générée (Lot 7)
        } catch (BusinessRuleException $e) {
            return $this->form('edit', $old, $this->ruleErrors($e), $id, 422);
        }

        Audit::log('maintenance.updated', 'maintenance_records', $id, array_intersect_key($row, $v), $v);
        Session::flash('success', 'La maintenance a été modifiée.');
        return Response::redirect(sprintf('/maintenances/%d', $id));
    }

    public function start(Request $request, int $id): Response
    {
        try {
            (new MaintenanceRepository())->start($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), sprintf('/maintenances/%d', $id));
        }

        Audit::log('maintenance.started', 'maintenance_records', $id, null, null);
        Session::flash('success', 'La maintenance est en cours.');
        return Response::redirect(sprintf('/maintenances/%d', $id));
    }

    /** Termine la maintenance : fin, coût et kilométrage (qui met aussi à jour le bus). */
    public function complete(Request $request, int $id): Response
    {
        $repo  = new MaintenanceRepository();
        $repo->findOrFail($id);
        $check = Validator::make($request->all(), [
            'ends_at'    => 'nullable|' . self::DATETIME,
            'cost'       => 'nullable|decimal|min:0|max:9999999999.99',
            'mileage_km' => 'nullable|int|min:0',
        ], self::LABELS);
        $old    = $this->oldFromRequest($request, ['ends_at', 'cost', 'mileage_km']);
        $errors = $check->errors();
        $v      = $check->validated();

        $endsAt = null;
        if (!isset($errors['ends_at']) && ($v['ends_at'] ?? null) !== null) {
            try {
                $endsAt = $repo->toUtc((string) $v['ends_at']);
            } catch (BusinessRuleException $e) {
                $errors['ends_at'] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            return $this->showPage($id, $errors, $old, 422);
        }

        $data = array_filter([
            'ends_at'    => $endsAt,
            'cost'       => $v['cost'] ?? null,
            'mileage_km' => $v['mileage_km'] ?? null,
        ], static fn ($x): bool => $x !== null);

        try {
            $repo->complete($id, $data, Auth::id());   // génère la dépense « Entretien & Réparations » (Lot 7)
        } catch (BusinessRuleException $e) {
            return $this->showPage($id, ['_global' => $e->getMessage()], $old, 422);
        }

        Audit::log('maintenance.completed', 'maintenance_records', $id, null, $data);
        Session::flash('success', 'La maintenance est terminée : le kilométrage du bus a été mis à jour.');
        return Response::redirect(sprintf('/maintenances/%d', $id));
    }

    public function cancel(Request $request, int $id): Response
    {
        try {
            (new MaintenanceRepository())->cancel($id, Auth::id());   // annulation : aucune dépense (Lot 7)
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), sprintf('/maintenances/%d', $id));
        }

        Audit::log('maintenance.cancelled', 'maintenance_records', $id, null, null);
        Session::flash('success', 'La maintenance a été annulée : le bus est de nouveau disponible.');
        return Response::redirect(sprintf('/maintenances/%d', $id));
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new MaintenanceRepository();
        $row  = $repo->findOrFail($id);
        $back = sprintf('/maintenances/%d', $id);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer cette maintenance.', $back);
        }

        try {
            $repo->delete($id);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $back);
        }

        Audit::log('maintenance.deleted', 'maintenance_records', $id, array_intersect_key($row, array_flip(['bus_id', 'maintenance_type', 'starts_at', 'status'])), null);
        Session::flash('success', 'La maintenance a été supprimée.');
        return Response::redirect('/maintenances');
    }

    // ------------------------------------------------------------------ outils

    /** @return array<string, string> */
    private function rules(): array
    {
        return [
            'maintenance_type' => 'required|in:preventive,corrective',
            'starts_at'        => 'required|' . self::DATETIME,
            'ends_at'          => 'nullable|' . self::DATETIME,
            'blocks_bus'       => 'bool',
            'description'      => 'nullable|string|max:1000',
            'supplier'         => 'nullable|string|max:150',
            'cost'             => 'nullable|decimal|min:0|max:9999999999.99',
            'mileage_km'       => 'nullable|int|min:0',
        ];
    }

    /**
     * Convertit les dates saisies (heure locale) en UTC ; ajoute les erreurs de date au tableau.
     *
     * @param array<string, mixed>  $v
     * @param array<string, string> $errors
     * @return array{starts_at: ?string, ends_at: ?string}
     */
    private function dates(MaintenanceRepository $repo, array $v, array &$errors): array
    {
        $out = ['starts_at' => null, 'ends_at' => null];
        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($errors[$field]) || ($v[$field] ?? null) === null) {
                continue;
            }
            try {
                $out[$field] = $repo->toUtc((string) $v[$field]);
            } catch (BusinessRuleException $e) {
                $errors[$field] = $e->getMessage();
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed>  $v
     * @param array<string, ?string> $dates
     * @return array<string, mixed>
     */
    private function data(array $v, array $dates): array
    {
        return [
            'maintenance_type' => $v['maintenance_type'],
            'starts_at'        => $dates['starts_at'],
            'ends_at'          => $dates['ends_at'],
            'blocks_bus'       => !empty($v['blocks_bus']) ? 1 : 0,
            'description'      => $v['description'] ?? null,
            'supplier'         => $v['supplier'] ?? null,
            'cost'             => $v['cost'] ?? 0,
            'mileage_km'       => $v['mileage_km'] ?? null,
        ];
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create' => Auth::can('maintenance.create'),
            'edit'   => Auth::can('maintenance.edit'),
            'delete' => Auth::can('maintenance.delete'),
            'upload' => Auth::can('documents.create'),
        ];
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $old
     */
    private function showPage(int $id, array $errors, array $old, int $status = 200): Response
    {
        $repo = new MaintenanceRepository();
        $m    = $repo->findOrFail($id);
        $bus  = (new BusRepository())->find((int) $m['bus_id']);
        $m['start_local'] = $repo->toLocal($m['starts_at']);
        $m['end_local']   = $repo->toLocal($m['ends_at']);

        return Response::html(View::render('maintenances/show', [
            'title'        => 'Maintenance',
            'user'         => Auth::user(),
            'm'            => $m,
            'bus'          => $bus,
            'typeLabels'   => self::TYPE_LABELS,
            'statusLabels' => self::STATUS_LABELS,
            'errors'       => $errors,
            'old'          => $old + [
                'ends_at'    => $this->nowLocalInput(),
                'cost'       => (string) $m['cost'],
                'mileage_km' => $m['mileage_km'] !== null ? (string) $m['mileage_km'] : ($bus !== null ? (string) $bus['mileage_km'] : ''),
            ],
            'documents'    => $this->documentsOf('maintenance', $id),
            'can'          => $this->can(),
        ]), $status);
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(string $mode, array $old, array $errors, ?int $id, int $status = 200): Response
    {
        $busLabel = '';
        if ($mode === 'edit' && $id !== null) {
            $busId    = (int) (new MaintenanceRepository())->findOrFail($id)['bus_id'];
            $busLabel = (string) ((new BusRepository())->find($busId)['plate_number'] ?? '');
        }

        return Response::html(View::render('maintenances/form', [
            'title'      => $mode === 'create' ? 'Nouvelle maintenance' : 'Modifier la maintenance',
            'user'       => Auth::user(),
            'mode'       => $mode,
            'id'         => $id,
            'old'        => $old,
            'errors'     => $errors,
            'buses'      => $this->busOptions(),
            'busLabel'   => $busLabel,
            'typeLabels' => self::TYPE_LABELS,
            'can'        => $this->can(),
        ]), $status);
    }
}
