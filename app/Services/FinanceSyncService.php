<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Repositories\Concerns\TenantClock;
use App\Repositories\TransactionCategoryRepository;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Liaison automatique entre l'exploitation et les finances (Lot 7, Partie 1).
 *
 * Chaque plein (fuel_logs) et chaque maintenance terminée (maintenance_records, statut « done »)
 * engendre une transaction de dépense (transactions, type « expense ») reliée par
 * fuel_logs.transaction_id / maintenance_records.transaction_id (uniques en base : au plus une
 * transaction par source). La synchronisation est une réconciliation idempotente, toujours
 * exécutée DANS la transaction SQL de l'appelant (FuelLogRepository / MaintenanceRepository) :
 *
 *  - création    : la transaction est insérée puis la source est reliée ;
 *  - modification : la transaction liée est mise à jour (jamais de doublon) ;
 *  - montant à 0  : la transaction ne peut pas exister (CHECK amount > 0) — l'ancienne liaison
 *                   est débranchée et la transaction supprimée logiquement ;
 *  - suppression logique / annulation de la source : liaison débranchée, transaction supprimée
 *    logiquement (elle reste retrouvable par sa référence FUEL-{id} / MAINT-{id} en cas de
 *    resynchronisation ultérieure, qui la restaurerait plutôt que d'en créer une seconde).
 *
 * Auteur (created_by, NOT NULL) : paramètre explicite $actorId, sinon l'utilisateur connecté
 * (Auth::id()) — mais seulement s'il appartient à cette entreprise : en CLI multi-entreprises,
 * la session peut être celle d'une autre entreprise, auquel cas l'auteur implicite est ignoré.
 * Sans auteur valide — contexte CLI / import sans acteur — la synchronisation est différée
 * (transaction_id laissé NULL, avertissement journalisé) : les contrôleurs web passent
 * toujours Auth::id(), et backfill() / database/lot7_setup.php réparent les lignes en attente.
 * Aucune transaction n'est jamais attribuée silencieusement à un autre utilisateur.
 *
 * Catégorie : « Carburant » (pleins) et « Entretien & Réparations » (maintenances), categories
 * système créées à l'activation ; si elles sont absentes, elles sont créées (findOrCreate).
 * Moyen de paiement : option explicite payment_method_id, sinon le code « cash », sinon le
 * premier moyen actif. Options reconnues : payment_method_id, category_id.
 */
final class FinanceSyncService
{
    use TenantClock;

    public const FUEL_CATEGORY_NAME        = 'Carburant';
    public const MAINTENANCE_CATEGORY_NAME = 'Entretien & Réparations';
    public const FUEL_REFERENCE_PREFIX     = 'FUEL-';
    public const MAINTENANCE_REFERENCE_PREFIX = 'MAINT-';

    private Tenant $tenant;

    public function __construct(?Tenant $tenant = null)
    {
        $tenant ??= Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Contexte entreprise (Tenant) manquant.');
        }
        $this->tenant = $tenant;
    }

    /**
     * Réconcilie la transaction de dépense d'un plein (création, modification).
     * À appeler dans la transaction SQL courante (sinon, la méthode ouvre la sienne).
     *
     * @param array<string, mixed> $options payment_method_id, category_id (facultatifs)
     * @return int|null id de la transaction liée, ou null (montant nul, ou aucun auteur disponible)
     */
    public function syncFuelLog(int $fuelId, ?int $actorId = null, array $options = []): ?int
    {
        $row = $this->loadSource('fuel_logs', $fuelId);

        return $this->reconcile(
            'fuel',
            $row,
            (float) $row['total_amount'],
            self::FUEL_CATEGORY_NAME,
            self::FUEL_REFERENCE_PREFIX . $fuelId,
            $this->localDate((string) $row['filled_at']),
            $this->fuelDescription($row),
            $actorId,
            $options
        );
    }

    /**
     * Débranche et supprime logiquement la transaction d'un plein supprimé.
     * À appeler après la suppression logique du plein, dans la même transaction SQL.
     */
    public function deleteFuelTransaction(int $fuelId, ?int $actorId = null): void
    {
        $this->detachAndSoftDelete('fuel_logs', $fuelId, self::FUEL_REFERENCE_PREFIX . $fuelId, $actorId);
    }

    /**
     * Réconcilie la transaction de dépense d'une maintenance : seul le statut « done » avec un
     * coût > 0 engendre une dépense (planifiée / en cours = pas encore engagée ; annulée = rien).
     *
     * @param array<string, mixed> $options payment_method_id, category_id (facultatifs)
     * @return int|null id de la transaction liée, ou null
     */
    public function syncMaintenanceRecord(int $maintenanceId, ?int $actorId = null, array $options = []): ?int
    {
        $row = $this->loadSource('maintenance_records', $maintenanceId);

        $amount = ((string) $row['status'] === 'done') ? (float) $row['cost'] : 0.0;
        $dateAt = (string) ($row['ends_at'] ?? $row['starts_at']);

        return $this->reconcile(
            'maintenance',
            $row,
            $amount,
            self::MAINTENANCE_CATEGORY_NAME,
            self::MAINTENANCE_REFERENCE_PREFIX . $maintenanceId,
            $this->localDate($dateAt),
            $this->maintenanceDescription($row),
            $actorId,
            $options
        );
    }

    /**
     * Débranche et supprime logiquement la transaction d'une maintenance supprimée / annulée.
     */
    public function deleteMaintenanceTransaction(int $maintenanceId, ?int $actorId = null): void
    {
        $this->detachAndSoftDelete('maintenance_records', $maintenanceId, self::MAINTENANCE_REFERENCE_PREFIX . $maintenanceId, $actorId);
    }

    /**
     * Répare les lignes existantes non encore reliées : pleins actifs avec un montant > 0 et
     * maintenances terminées avec un coût > 0, sans transaction liée. Idempotent (les lignes
     * déjà reliées ne sont pas retraitées). Chaque ligne est synchronisée dans sa propre
     * transaction : un échec sur l'une n'annule pas les autres.
     *
     * @return array{fuel: int, maintenance: int, skipped_no_actor: int} transactions créées ou mises à jour
     */
    public function backfill(?int $actorId = null): array
    {
        $actorId = $this->resolveActor($actorId);
        $result  = ['fuel' => 0, 'maintenance' => 0, 'skipped_no_actor' => 0];

        $fuels = Database::select(
            'SELECT id FROM fuel_logs WHERE company_id = ? AND deleted_at IS NULL AND transaction_id IS NULL AND total_amount > 0 ORDER BY id ASC',
            [$this->tenant->id()]
        );
        foreach ($fuels as $f) {
            if ($actorId === null) {
                $result['skipped_no_actor']++;
                continue;
            }
            try {
                $txId = Database::transaction(fn (): ?int => $this->syncFuelLog((int) $f['id'], $actorId));
                if ($txId !== null) {
                    $result['fuel']++;
                }
            } catch (BusinessRuleException | NotFoundException $e) {
                Logger::warning('finance.backfill.fuel_failed', ['fuel_id' => (int) $f['id'], 'error' => $e->getMessage()]);
            }
        }

        $maintenances = Database::select(
            "SELECT id FROM maintenance_records
              WHERE company_id = ? AND deleted_at IS NULL AND transaction_id IS NULL
                AND status = 'done' AND cost > 0 ORDER BY id ASC",
            [$this->tenant->id()]
        );
        foreach ($maintenances as $m) {
            if ($actorId === null) {
                $result['skipped_no_actor']++;
                continue;
            }
            try {
                $txId = Database::transaction(fn (): ?int => $this->syncMaintenanceRecord((int) $m['id'], $actorId));
                if ($txId !== null) {
                    $result['maintenance']++;
                }
            } catch (BusinessRuleException | NotFoundException $e) {
                Logger::warning('finance.backfill.maintenance_failed', ['maintenance_id' => (int) $m['id'], 'error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    // ------------------------------------------------------------------ réconciliation

    /**
     * @param 'fuel'|'maintenance' $kind
     * @param array<string, mixed> $row ligne source (fuel_logs ou maintenance_records)
     * @param array<string, mixed> $options
     */
    private function reconcile(
        string $kind,
        array $row,
        float $amount,
        string $categoryName,
        string $reference,
        string $transactionDate,
        string $description,
        ?int $actorId,
        array $options
    ): ?int {
        $sourceTable = $kind === 'fuel' ? 'fuel_logs' : 'maintenance_records';
        $sourceId    = (int) $row['id'];
        $linkedId    = isset($row['transaction_id']) && $row['transaction_id'] !== null ? (int) $row['transaction_id'] : null;

        // Montant nul ou pas encore engagé : aucune transaction possible (amount > 0), on débranche l'existante.
        if ($amount <= 0) {
            if ($linkedId !== null) {
                $this->unlinkAndSoftDelete($sourceTable, $sourceId, $linkedId, $this->resolveActor($actorId));
            }
            return null;
        }

        $actorId = $this->resolveActor($actorId);
        if ($actorId === null) {
            Logger::warning('finance.sync_skipped_no_actor', [
                'source'    => $sourceTable,
                'source_id' => $sourceId,
                'amount'    => $amount,
            ]);
            return null;
        }
        $this->assertTenantUser($actorId);

        $categoryId = $this->resolveCategoryId($categoryName, $options);
        $paymentId  = $this->resolvePaymentMethodId($options);

        // Retrouve la transaction existante : d'abord par la liaison, sinon par la référence
        // (restauration d'une transaction supprimée logiquement plutôt qu'un doublon).
        $tx = $linkedId !== null ? $this->loadTransaction($linkedId) : null;
        if ($tx === null) {
            $tx = $this->loadTransactionByReference($reference, $sourceTable, $sourceId);
        }

        $fields = [
            'category_id'       => $categoryId,
            'type'              => 'expense',
            'payment_method_id' => $paymentId,
            'created_by'        => $actorId,
            'amount'            => round($amount, 2),
            'transaction_date'  => $transactionDate,
            'description'       => mb_substr($description, 0, 500),
            'reference'         => $reference,
            'bus_id'            => (int) $row['bus_id'],
            'route_id'          => null,
            'departure_id'      => null,
        ];

        if ($tx === null) {
            $txId = Database::insert(
                'INSERT INTO transactions
                   (company_id, category_id, type, payment_method_id, created_by, amount, transaction_date, description, reference, bus_id, route_id, departure_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$this->tenant->id(), ...array_values($fields)]
            );
        } else {
            $txId = (int) $tx['id'];
            $sets     = [];
            $params   = [];
            foreach ($fields as $column => $value) {
                $sets[]   = $column . ' = ?';
                $params[] = $value;
            }
            // Restauration incluse : une transaction supprimée logiquement redevient active
            // (c'est le même plein / la même maintenance qui est resynchronisé).
            $sets[]   = 'deleted_at = NULL';
            $sets[]   = 'deleted_by = NULL';
            $params[] = $txId;
            $params[] = $this->tenant->id();
            Database::execute(
                'UPDATE transactions SET ' . implode(', ', $sets) . ' WHERE id = ? AND company_id = ?',
                $params
            );
        }

        $this->link($sourceTable, $sourceId, $txId);

        return $txId;
    }

    /**
     * Débranche la source puis supprime logiquement sa transaction (ou celle retrouvée par référence).
     */
    private function detachAndSoftDelete(string $sourceTable, int $sourceId, string $reference, ?int $actorId): void
    {
        $row = Database::selectOne(
            "SELECT transaction_id FROM {$sourceTable} WHERE company_id = ? AND id = ? LIMIT 1",
            [$this->tenant->id(), $sourceId]
        );
        $txId = isset($row['transaction_id']) && $row['transaction_id'] !== null ? (int) $row['transaction_id'] : null;
        if ($txId === null) {
            $tx = $this->loadTransactionByReference($reference, $sourceTable, $sourceId);
            $txId = $tx !== null && $tx['deleted_at'] === null ? (int) $tx['id'] : null;
        }
        if ($txId !== null) {
            $this->unlinkAndSoftDelete($sourceTable, $sourceId, $txId, $this->resolveActor($actorId));
        }
    }

    private function unlinkAndSoftDelete(string $sourceTable, int $sourceId, int $transactionId, ?int $actorId): void
    {
        // deleted_by doit respecter la FK (company_id, deleted_by) : un acteur absent ou hors
        // entreprise donne un deleted_by NULL plutôt qu'une erreur qui annulerait la suppression.
        if ($actorId !== null && !$this->tenantUserExists($actorId)) {
            $actorId = null;
        }
        Database::execute(
            "UPDATE {$sourceTable} SET transaction_id = NULL WHERE company_id = ? AND id = ? AND transaction_id = ?",
            [$this->tenant->id(), $sourceId, $transactionId]
        );
        Database::execute(
            'UPDATE transactions SET deleted_at = CURRENT_TIMESTAMP, deleted_by = ?
              WHERE company_id = ? AND id = ? AND deleted_at IS NULL',
            [$actorId, $this->tenant->id(), $transactionId]
        );
    }

    private function link(string $sourceTable, int $sourceId, int $transactionId): void
    {
        Database::execute(
            "UPDATE {$sourceTable} SET transaction_id = ? WHERE company_id = ? AND id = ? AND (transaction_id IS NULL OR transaction_id = ?)",
            [$transactionId, $this->tenant->id(), $sourceId, $transactionId]
        );
    }

    // ------------------------------------------------------------------ résolutions

    private function resolveActor(?int $actorId): ?int
    {
        if ($actorId !== null && $actorId > 0) {
            return $actorId;   // explicite : assertTenantUser() tranchera (refus si autre entreprise)
        }

        // Repli sur la session : retenu uniquement si l'utilisateur connecté appartient bien
        // à cette entreprise. Sinon (CLI manipulant plusieurs entreprises, import…), aucun
        // auteur implicite : la synchronisation sera différée plutôt que rejetée en bloc.
        $authId = Auth::id();

        return ($authId !== null && $this->tenantUserExists($authId)) ? $authId : null;
    }

    private function assertTenantUser(int $actorId): void
    {
        if (!$this->tenantUserExists($actorId)) {
            throw new BusinessRuleException('FINANCE_ACTOR_INVALID', 'L\'auteur de la transaction générée n\'appartient pas à l\'entreprise.');
        }
    }

    private function tenantUserExists(int $actorId): bool
    {
        return Database::selectOne(
            'SELECT id FROM users WHERE company_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1',
            [$this->tenant->id(), $actorId]
        ) !== null;
    }

    /** @param array<string, mixed> $options */
    private function resolveCategoryId(string $defaultName, array $options): int
    {
        $categories = new TransactionCategoryRepository($this->tenant);

        $explicit = (int) ($options['category_id'] ?? 0);
        if ($explicit > 0) {
            $row = $categories->find($explicit);
            if ($row === null) {
                throw new NotFoundException('Catégorie introuvable.');
            }
            if ((string) $row['type'] !== 'expense') {
                throw new BusinessRuleException('FINANCE_CATEGORY_TYPE_MISMATCH', 'La catégorie d\'une dépense générée automatiquement doit être une catégorie de dépenses.');
            }
            return $explicit;
        }

        $row = $categories->findOrCreate($defaultName, 'expense', true);

        return (int) $row['id'];
    }

    /** @param array<string, mixed> $options */
    private function resolvePaymentMethodId(array $options): int
    {
        $explicit = (int) ($options['payment_method_id'] ?? 0);
        if ($explicit > 0) {
            $row = Database::selectOne('SELECT is_active FROM payment_methods WHERE id = ? LIMIT 1', [$explicit]);
            if ($row !== null && (int) $row['is_active'] === 1) {
                return $explicit;
            }
            if ($row !== null) {
                throw new BusinessRuleException('FINANCE_PAYMENT_METHOD_INACTIVE', 'Ce moyen de paiement est désactivé.');
            }
            throw new BusinessRuleException('FINANCE_PAYMENT_METHOD_INVALID', 'Moyen de paiement introuvable.');
        }

        foreach (['cash', 'other'] as $code) {
            $row = Database::selectOne('SELECT id FROM payment_methods WHERE code = ? AND is_active = 1 LIMIT 1', [$code]);
            if ($row !== null) {
                return (int) $row['id'];
            }
        }
        $row = Database::selectOne('SELECT id FROM payment_methods WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
        if ($row === null) {
            throw new BusinessRuleException(
                'FINANCE_PAYMENT_METHOD_MISSING',
                'Aucun moyen de paiement actif : impossible de générer la transaction (exécutez database/seed_reference.sql).'
            );
        }

        return (int) $row['id'];
    }

    // ------------------------------------------------------------------ lectures

    /**
     * Ligne source active de l'entreprise (404 si inexistante, autre entreprise, ou supprimée logiquement).
     *
     * @return array<string, mixed>
     */
    private function loadSource(string $table, int $id): array
    {
        $row = Database::selectOne(
            "SELECT * FROM {$table} WHERE company_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1",
            [$this->tenant->id(), $id]
        );
        if ($row === null) {
            throw new NotFoundException('Ressource introuvable.');
        }

        return $row;
    }

    /**
     * Transaction par id, y compris supprimée logiquement (restauration possible), ou null.
     *
     * @return array<string, mixed>|null
     */
    private function loadTransaction(int $id): ?array
    {
        return Database::selectOne(
            'SELECT * FROM transactions WHERE company_id = ? AND id = ? LIMIT 1',
            [$this->tenant->id(), $id]
        );
    }

    /**
     * Transaction retrouvée par sa référence FUEL-{id} / MAINT-{id}, à condition qu'elle ne soit
     * pas déjà reliée à une autre ligne source (garde anti-doublon / contre-adoption abusive).
     *
     * @return array<string, mixed>|null
     */
    private function loadTransactionByReference(string $reference, string $sourceTable, int $sourceId): ?array
    {
        $candidates = Database::select(
            'SELECT * FROM transactions WHERE company_id = ? AND reference = ? ORDER BY id DESC',
            [$this->tenant->id(), $reference]
        );
        foreach ($candidates as $tx) {
            if ((string) $tx['type'] !== 'expense') {
                continue;   // une saisie manuelle portant fortuitement la même référence n'est jamais adoptée
            }
            $txId = (int) $tx['id'];
            // Liée ailleurs ? Dans l'autre table, toute liaison est « ailleurs » (les id sont
            // propres à chaque table) ; dans la table source, on exclut la ligne courante.
            $linkedInFuel = $sourceTable === 'fuel_logs'
                ? Database::selectOne('SELECT 1 AS found FROM fuel_logs WHERE company_id = ? AND transaction_id = ? AND id <> ? LIMIT 1', [$this->tenant->id(), $txId, $sourceId])
                : Database::selectOne('SELECT 1 AS found FROM fuel_logs WHERE company_id = ? AND transaction_id = ? LIMIT 1', [$this->tenant->id(), $txId]);
            $linkedInMaintenance = $sourceTable === 'maintenance_records'
                ? Database::selectOne('SELECT 1 AS found FROM maintenance_records WHERE company_id = ? AND transaction_id = ? AND id <> ? LIMIT 1', [$this->tenant->id(), $txId, $sourceId])
                : Database::selectOne('SELECT 1 AS found FROM maintenance_records WHERE company_id = ? AND transaction_id = ? LIMIT 1', [$this->tenant->id(), $txId]);
            if ($linkedInFuel === null && $linkedInMaintenance === null) {
                return $tx;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ libellés

    /** Date locale (AAAA-MM-JJ) d'un DATETIME UTC de la source : transaction_date est une DATE locale. */
    private function localDate(string $utc): string
    {
        return $this->toLocal($utc, 'Y-m-d');
    }

    /** @param array<string, mixed> $row */
    private function fuelDescription(array $row): string
    {
        $plate = Database::selectOne(
            'SELECT plate_number FROM buses WHERE company_id = ? AND id = ? LIMIT 1',
            [$this->tenant->id(), (int) $row['bus_id']]
        );
        $label = sprintf(
            'Carburant — plein du %s (%s)',
            (new DateTimeImmutable((string) $row['filled_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($this->tenant->timezone()))->format('d/m/Y'),
            $plate['plate_number'] ?? 'bus ' . (int) $row['bus_id']
        );
        $station = trim((string) ($row['station'] ?? ''));
        if ($station !== '') {
            $label .= ' — ' . $station;
        }

        return $label;
    }

    /** @param array<string, mixed> $row */
    private function maintenanceDescription(array $row): string
    {
        $plate = Database::selectOne(
            'SELECT plate_number FROM buses WHERE company_id = ? AND id = ? LIMIT 1',
            [$this->tenant->id(), (int) $row['bus_id']]
        );
        $type  = ((string) $row['maintenance_type'] === 'preventive') ? 'Maintenance préventive' : 'Maintenance corrective';
        $label = sprintf('%s (%s)', $type, $plate['plate_number'] ?? 'bus ' . (int) $row['bus_id']);
        $desc  = trim((string) ($row['description'] ?? ''));
        if ($desc !== '') {
            $label .= ' — ' . $desc;
        }
        $supplier = trim((string) ($row['supplier'] ?? ''));
        if ($supplier !== '') {
            $label .= ' — ' . $supplier;
        }

        return $label;
    }
}
