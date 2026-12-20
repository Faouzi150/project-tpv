<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use App\Repositories\Concerns\Paginates;
use App\Repositories\Concerns\TenantClock;
use App\Repositories\Concerns\TracksBusMileage;
use App\Services\FinanceSyncService;

/**
 * Maintenance des bus (maintenance_records).
 *
 * Dates (starts_at, ends_at) en UTC. Une maintenance « planned » ou « in_progress » avec blocks_bus = 1 rend le bus
 * indisponible sur sa période : sp_assert_bus_available refuse alors toute affectation (erreur SQL 51012,
 * BUS_IN_MAINTENANCE). Une fin NULL = indisponibilité sans date de fin.
 *
 * Règles applicatives (triggers.sql ne contrôle que le sens « affectation d'un départ ») :
 *  - on ne peut pas bloquer un bus déjà engagé sur un départ planifié / affecté / en cours de la période (MAINTENANCE_CONFLICT) ;
 *  - une maintenance préventive terminée porte le kilométrage du bus (MAINTENANCE_MILEAGE_REQUIRED) : c'est la référence de la vidange suivante ;
 *  - une maintenance terminée met à jour le kilométrage du bus ; terminée ou annulée, elle n'est plus modifiable ;
 *  - Lot 7 : une maintenance terminée (done) avec un coût > 0 engendre une transaction de dépense
 *    « Entretien & Réparations » (FinanceSyncService) dans la même transaction SQL — à la création
 *    directe au statut done comme à complete() ; l'annulation ou la suppression logique d'une
 *    maintenance encore ouverte ne laisse aucune transaction. L'auteur est le paramètre $actorId
 *    (défaut : $data['created_by'], puis l'utilisateur connecté) ; sans auteur, la liaison est
 *    différée (transaction_id NULL, rattrapage par FinanceSyncService::backfill()).
 * Le statut ne change que par start(), complete() et cancel().
 */
final class MaintenanceRepository extends TenantRepository
{
    use Paginates;
    use TenantClock;
    use TracksBusMileage;

    public const TYPES      = ['preventive', 'corrective'];
    public const STATUSES   = ['planned', 'in_progress', 'done', 'cancelled'];
    public const OPEN       = ['planned', 'in_progress'];
    private const OPEN_END  = '9999-12-31 23:59:59';

    protected function table(): string
    {
        return 'maintenance_records';
    }

    /**
     * Liste paginée, la plus récente d'abord.
     * $filters : bus_id, type, status, blocks (1/0), date_from / date_to (jours locaux AAAA-MM-JJ, sur starts_at).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['m.company_id = ?', 'm.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $busId = (int) ($filters['bus_id'] ?? 0);
        if ($busId > 0) {
            $where[]  = 'm.bus_id = ?';
            $params[] = $busId;
        }
        $type = (string) ($filters['type'] ?? '');
        if (in_array($type, self::TYPES, true)) {
            $where[]  = 'm.maintenance_type = ?';
            $params[] = $type;
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $where[]  = 'm.status = ?';
            $params[] = $status;
        }
        if (isset($filters['blocks']) && in_array((string) $filters['blocks'], ['0', '1'], true)) {
            $where[]  = 'm.blocks_bus = ?';
            $params[] = (int) $filters['blocks'];
        }
        $from = $this->dateOrNull($filters['date_from'] ?? null);
        if ($from !== null) {
            $where[]  = 'm.starts_at >= ?';
            $params[] = $this->utcDayRange($from)[0];
        }
        $to = $this->dateOrNull($filters['date_to'] ?? null);
        if ($to !== null) {
            $where[]  = 'm.starts_at < ?';
            $params[] = $this->utcDayRange($to)[1];
        }

        return $this->paginate(
            'm.*, b.plate_number',
            'FROM maintenance_records m JOIN buses b ON b.company_id = m.company_id AND b.id = m.bus_id',
            implode(' AND ', $where),
            $params,
            'm.starts_at DESC, m.id DESC',
            $page,
            $perPage
        );
    }

    /**
     * Dernière maintenance préventive terminée avec kilométrage (kilométrage le plus élevé), ou null.
     *
     * @return array<string, mixed>|null
     */
    public function lastPreventiveDone(int $busId): ?array
    {
        return Database::selectOne(
            "SELECT * FROM maintenance_records
              WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL
                AND maintenance_type = 'preventive' AND status = 'done' AND mileage_km IS NOT NULL
              ORDER BY mileage_km DESC, starts_at DESC LIMIT 1",
            [$this->tenant->id(), $busId]
        );
    }

    /**
     * Départs non terminés du bus qui chevauchent la période (la fin NULL = sans limite).
     *
     * @return list<array<string, mixed>> id, service_date, scheduled_departure_at, scheduled_arrival_at, status
     */
    public function conflictingDepartures(int $busId, string $startsAt, ?string $endsAt): array
    {
        return Database::select(
            "SELECT id, service_date, scheduled_departure_at, scheduled_arrival_at, status
               FROM departures
              WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL
                AND status IN ('planned', 'assigned', 'in_progress')
                AND scheduled_departure_at < ? AND scheduled_arrival_at > ?
              ORDER BY scheduled_departure_at",
            [$this->tenant->id(), $busId, $endsAt ?? self::OPEN_END, $startsAt]
        );
    }

    /**
     * Programme (ou enregistre) une maintenance. Statut initial : planned (défaut), in_progress ou done (historique).
     * Une création directe au statut « done » génère immédiatement sa transaction de dépense.
     *
     * @param array<string, mixed> $data bus_id, maintenance_type, starts_at (UTC), ends_at (UTC, facultatif), blocks_bus (défaut 1),
     *                                   description, supplier, cost, mileage_km, status,
     *                                   created_by / payment_method_id / category_id (options de la transaction générée)
     * @param int|null $actorId auteur de la transaction générée (défaut : $data['created_by'], puis Auth::id())
     * @throws BusinessRuleException MAINTENANCE_INVALID, MAINTENANCE_MILEAGE_REQUIRED, MAINTENANCE_CONFLICT, MILEAGE_DECREASE, BUS_SOLD
     * @throws NotFoundException bus d'une autre entreprise
     */
    public function schedule(array $data, ?int $actorId = null): int
    {
        $actorId = $actorId ?? ((int) ($data['created_by'] ?? 0) > 0 ? (int) $data['created_by'] : null);
        $options = $this->syncOptions($data);
        $clean = $this->normalize($data, null);
        if ($clean['status'] === 'cancelled') {
            throw new BusinessRuleException('MAINTENANCE_INVALID', 'Une maintenance ne peut pas être créée directement au statut « annulée ».');
        }

        $id = 0;
        Database::transaction(function () use (&$id, $clean, $actorId, $options): void {
            $this->lockBus((int) $clean['bus_id']);
            $this->assertNoDepartureConflict($clean);
            if ($clean['status'] === 'done') {
                $this->registerMileage((int) $clean['bus_id'], $clean['mileage_km'], (string) ($clean['ends_at'] ?? $clean['starts_at']));
            }
            $id = $this->insert($clean);
            (new FinanceSyncService($this->tenant))->syncMaintenanceRecord($id, $actorId, $options);
        });
        return $id;
    }

    /**
     * Modifie une maintenance planifiée ou en cours (pas son statut ni son bus), puis resynchronise
     * sa (future) transaction : ouverte, elle n'en a pas — toute liaison héritée serait débranchée.
     *
     * @param array<string, mixed> $data
     * @param int|null $actorId auteur de la transaction générée (défaut : $data['created_by'], puis Auth::id())
     * @throws BusinessRuleException MAINTENANCE_LOCKED, MAINTENANCE_BUS_LOCKED, MAINTENANCE_STATUS_ACTION, MAINTENANCE_INVALID, MAINTENANCE_CONFLICT
     */
    public function update(int $id, array $data, ?int $actorId = null): int
    {
        $actorId = $actorId ?? ((int) ($data['created_by'] ?? 0) > 0 ? (int) $data['created_by'] : null);
        $options = $this->syncOptions($data);
        $old = $this->findOrFail($id);
        if (!in_array($old['status'], self::OPEN, true)) {
            throw new BusinessRuleException('MAINTENANCE_LOCKED', 'Une maintenance terminée ou annulée n\'est plus modifiable.');
        }
        if (isset($data['bus_id']) && (int) $data['bus_id'] !== (int) $old['bus_id']) {
            throw new BusinessRuleException('MAINTENANCE_BUS_LOCKED', 'Le bus d\'une maintenance ne peut pas être modifié : créez une nouvelle maintenance.');
        }
        if (isset($data['status']) && $data['status'] !== $old['status']) {
            throw new BusinessRuleException('MAINTENANCE_STATUS_ACTION', 'Pour changer le statut, utilisez les actions Démarrer, Terminer ou Annuler.');
        }
        unset($data['bus_id'], $data['status']);

        $clean = $this->normalize(array_merge($old, $data), $id);
        unset($clean['bus_id'], $clean['status']);
        $merged = $clean + ['bus_id' => (int) $old['bus_id'], 'status' => $old['status']];

        $affected = 0;
        Database::transaction(function () use (&$affected, $id, $clean, $merged, $actorId, $options): void {
            $this->lockBus((int) $merged['bus_id']);
            $this->assertNoDepartureConflict($merged);
            $affected = parent::update($id, $clean);
            (new FinanceSyncService($this->tenant))->syncMaintenanceRecord($id, $actorId, $options);
        });
        return $affected;
    }

    /** « planned » -> « in_progress ». */
    public function start(int $id): void
    {
        $row = $this->findOrFail($id);
        if ($row['status'] !== 'planned') {
            throw new BusinessRuleException('MAINTENANCE_STATE', 'Seule une maintenance planifiée peut démarrer.');
        }
        $this->setStatus($id, 'in_progress');
    }

    /**
     * Termine une maintenance planifiée ou en cours : fin (défaut : maintenant), coût, kilométrage, mise à jour du bus,
     * et génération de sa transaction de dépense (si coût > 0), dans la même transaction SQL.
     *
     * @param array<string, mixed> $data ends_at (UTC), cost, mileage_km, description, supplier,
     *                                   created_by / payment_method_id / category_id (options de la transaction générée)
     * @param int|null $actorId auteur de la transaction générée (défaut : $data['created_by'], puis Auth::id())
     * @throws BusinessRuleException MAINTENANCE_STATE, MAINTENANCE_INVALID, MAINTENANCE_MILEAGE_REQUIRED, MILEAGE_DECREASE
     */
    public function complete(int $id, array $data = [], ?int $actorId = null): void
    {
        $actorId = $actorId ?? ((int) ($data['created_by'] ?? 0) > 0 ? (int) $data['created_by'] : null);
        $options = $this->syncOptions($data);
        $old = $this->findOrFail($id);
        if (!in_array($old['status'], self::OPEN, true)) {
            throw new BusinessRuleException('MAINTENANCE_STATE', 'Seule une maintenance planifiée ou en cours peut être terminée.');
        }

        $endsAt = $data['ends_at'] ?? null;
        if ($endsAt === null || $endsAt === '') {
            $endsAt = max($this->nowUtc(), (string) $old['starts_at']);
        }
        $clean = $this->normalize(array_merge($old, array_diff_key($data, ['status' => 1, 'bus_id' => 1]), ['ends_at' => $endsAt, 'status' => 'done']), $id);
        unset($clean['bus_id']);

        Database::transaction(function () use ($id, $clean, $old, $actorId, $options): void {
            $this->lockBus((int) $old['bus_id']);
            $this->registerMileage((int) $old['bus_id'], $clean['mileage_km'], (string) $clean['ends_at']);
            parent::update($id, $clean);
            (new FinanceSyncService($this->tenant))->syncMaintenanceRecord($id, $actorId, $options);
        });
    }

    /**
     * « planned » ou « in_progress » -> « cancelled » : le bus est de nouveau disponible et toute
     * transaction éventuellement liée est supprimée logiquement (une annulation n'est pas une dépense).
     */
    public function cancel(int $id, ?int $actorId = null): void
    {
        $row = $this->findOrFail($id);
        if (!in_array($row['status'], self::OPEN, true)) {
            throw new BusinessRuleException('MAINTENANCE_STATE', 'Seule une maintenance planifiée ou en cours peut être annulée.');
        }
        Database::transaction(function () use ($id, $actorId): void {
            $this->setStatus($id, 'cancelled');
            (new FinanceSyncService($this->tenant))->syncMaintenanceRecord($id, $actorId);
        });
    }

    /**
     * Suppression logique : uniquement une maintenance planifiée ou annulée (l'historique terminé est conservé,
     * et sa transaction avec lui). La transaction éventuellement liée est supprimée logiquement dans la
     * même transaction SQL.
     *
     * @throws BusinessRuleException MAINTENANCE_STATE
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $row = $this->findOrFail($id);
        if (!in_array($row['status'], ['planned', 'cancelled'], true)) {
            throw new BusinessRuleException('MAINTENANCE_STATE', 'Seule une maintenance planifiée ou annulée peut être supprimée.');
        }

        $deleted = false;
        Database::transaction(function () use (&$deleted, $id, $deletedBy): void {
            $deleted = parent::delete($id, $deletedBy);
            (new FinanceSyncService($this->tenant))->deleteMaintenanceTransaction($id, $deletedBy);
        });
        return $deleted;
    }

    /**
     * Options de la transaction générée transmises dans $data (non stockées sur la maintenance).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function syncOptions(array $data): array
    {
        $options = [];
        foreach (['payment_method_id', 'category_id'] as $key) {
            if (isset($data[$key]) && (int) $data[$key] > 0) {
                $options[$key] = (int) $data[$key];
            }
        }

        return $options;
    }

    // ------------------------------------------------------------------ outils

    private function setStatus(int $id, string $status): void
    {
        Database::execute(
            'UPDATE maintenance_records SET status = ? WHERE company_id = ? AND id = ? AND deleted_at IS NULL',
            [$status, $this->tenant->id(), $id]
        );
    }

    /**
     * Verrouille la ligne du bus (la même que sp_assert_bus_available) : une maintenance et une affectation du
     * même bus ne peuvent pas se valider en même temps.
     *
     * @return array<string, mixed>
     */
    private function lockBus(int $busId): array
    {
        $bus = Database::selectOne(
            'SELECT id, status, mileage_km FROM buses WHERE company_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE',
            [$this->tenant->id(), $busId]
        );
        if ($bus === null) {
            throw new NotFoundException('Bus introuvable.');
        }
        if ($bus['status'] === 'sold') {
            throw new BusinessRuleException('BUS_SOLD', 'Ce bus est vendu : aucune maintenance ne peut lui être attribuée.');
        }
        return $bus;
    }

    /** @param array<string, mixed> $row bus_id, status, blocks_bus, starts_at, ends_at */
    private function assertNoDepartureConflict(array $row): void
    {
        if ((int) $row['blocks_bus'] !== 1 || !in_array($row['status'], self::OPEN, true)) {
            return;
        }
        $departures = $this->conflictingDepartures((int) $row['bus_id'], (string) $row['starts_at'], $row['ends_at'] !== null ? (string) $row['ends_at'] : null);
        if ($departures !== []) {
            throw new BusinessRuleException(
                'MAINTENANCE_CONFLICT',
                sprintf(
                    'Ce bus est déjà engagé sur %d départ(s) pendant cette période (premier : %s) : désaffectez-les avant de l\'immobiliser.',
                    count($departures),
                    $this->toLocal($departures[0]['scheduled_departure_at'])
                )
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, ?int $excludeId): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('MAINTENANCE_INVALID', $message);

        $type = (string) ($data['maintenance_type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            throw $fail('Type de maintenance invalide (préventive ou corrective).');
        }
        $status = (string) ($data['status'] ?? 'planned');
        if (!in_array($status, self::STATUSES, true)) {
            throw $fail('Statut de maintenance invalide.');
        }

        $starts = $this->utcOrNull($data['starts_at'] ?? null);
        if ($starts === null) {
            throw $fail('La date de début est obligatoire (UTC, AAAA-MM-JJ HH:MM:SS).');
        }
        $endsRaw = $data['ends_at'] ?? null;
        $ends    = ($endsRaw === null || $endsRaw === '') ? null : $this->utcOrNull($endsRaw);
        if (($endsRaw !== null && $endsRaw !== '') && $ends === null) {
            throw $fail('La date de fin est invalide.');
        }
        if ($status === 'done' && $ends === null) {
            $ends = $starts;
        }
        if ($ends !== null && $ends < $starts) {
            throw $fail('La fin ne peut pas précéder le début.');
        }

        $description = trim((string) ($data['description'] ?? ''));
        $supplier    = trim((string) ($data['supplier'] ?? ''));
        if (mb_strlen($description) > 1000 || mb_strlen($supplier) > 150) {
            throw $fail('Description (1000 caractères) ou fournisseur (150 caractères) trop long.');
        }

        $cost = $this->decimalOrNull($data['cost'] ?? 0);
        if ($cost === null || $cost > 9999999999.99) {
            throw $fail('Le coût doit être un montant positif.');
        }

        $mileage = null;
        if (isset($data['mileage_km']) && $data['mileage_km'] !== '') {
            if (!is_numeric($data['mileage_km']) || (int) $data['mileage_km'] < 0 || (int) $data['mileage_km'] != $data['mileage_km'] || (int) $data['mileage_km'] > 4294967295) {
                throw $fail('Le kilométrage doit être un nombre entier positif.');
            }
            $mileage = (int) $data['mileage_km'];
        }
        if ($status === 'done' && $type === 'preventive' && $mileage === null) {
            throw new BusinessRuleException(
                'MAINTENANCE_MILEAGE_REQUIRED',
                'Le kilométrage du bus est obligatoire pour une maintenance préventive terminée : il sert de référence pour la prochaine vidange.'
            );
        }

        $blocks = array_key_exists('blocks_bus', $data) ? (!empty($data['blocks_bus']) ? 1 : 0) : 1;

        $clean = [
            'maintenance_type' => $type,
            'description'      => $description !== '' ? $description : null,
            'starts_at'        => $starts,
            'ends_at'          => $ends,
            'blocks_bus'       => $blocks,
            'mileage_km'       => $mileage,
            'supplier'         => $supplier !== '' ? $supplier : null,
            'cost'             => $cost,
            'status'           => $status,
        ];
        if (isset($data['bus_id'])) {
            $clean['bus_id'] = (int) $data['bus_id'];
        }
        return $clean;
    }
}
