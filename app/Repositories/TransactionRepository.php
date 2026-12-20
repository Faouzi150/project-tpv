<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Auth;
use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;
use App\Repositories\Concerns\TenantClock;

/**
 * Transactions financières saisies manuellement (transactions) : recettes et dépenses en DZD.
 *
 * Le montant est toujours positif (amount > 0, CHECK en base) : le signe est porté par le type,
 * lui-même imposé par la catégorie (FK composite (company_id, category_id, type)).
 *
 * Deux familles de transactions cohabitent :
 *  - les saisies manuelles, gérées ici (création / modification / suppression logique) ;
 *  - les dépenses générées automatiquement par les pleins et les maintenances terminées
 *    (FinanceSyncService, reliées par fuel_logs.transaction_id / maintenance_records.transaction_id) :
 *    elles ne se modifient ni ne se suppriment ici (FINANCE_TRANSACTION_AUTO) — on modifie la source
 *    (le plein ou la maintenance), la transaction est resynchronisée dans la même transaction SQL.
 *
 * L'auteur (created_by, NOT NULL en base) est résolu ainsi : paramètre $actorId explicite,
 * sinon $data['created_by'], sinon l'utilisateur connecté (Auth::id()). Aucune résolution possible
 * = refus (FINANCE_ACTOR_REQUIRED) pour une saisie manuelle.
 */
final class TransactionRepository extends TenantRepository
{
    use Paginates;
    use TenantClock;

    public const TYPES = ['income', 'expense'];

    protected function table(): string
    {
        return 'transactions';
    }

    /**
     * Liste paginée, la plus récente d'abord (par date de transaction).
     * $filters : type, category_id, bus_id, route_id, departure_id, payment_method_id,
     *            date_from / date_to (jours locaux AAAA-MM-JJ, inclus), q (description, référence, plaque…).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['t.company_id = ?', 't.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $type = (string) ($filters['type'] ?? '');
        if (in_array($type, self::TYPES, true)) {
            $where[]  = 't.type = ?';
            $params[] = $type;
        }
        foreach (['category_id', 'bus_id', 'route_id', 'departure_id', 'payment_method_id'] as $key) {
            $v = (int) ($filters[$key] ?? 0);
            if ($v > 0) {
                $where[]  = "t.{$key} = ?";
                $params[] = $v;
            }
        }
        $from = $this->dateOrNull($filters['date_from'] ?? null);
        if ($from !== null) {
            $where[]  = 't.transaction_date >= ?';
            $params[] = $from;
        }
        $to = $this->dateOrNull($filters['date_to'] ?? null);
        if ($to !== null) {
            $where[]  = 't.transaction_date <= ?';
            $params[] = $to;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like     = $this->likeTerm($q);
            $where[]  = '(t.description LIKE ? OR t.reference LIKE ? OR b.plate_number LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        return $this->paginate(
            "t.*, c.name AS category_name, pm.code AS payment_code, pm.name AS payment_name,
             b.plate_number, r.code AS route_code, r.name AS route_name,
             CASE WHEN f.id IS NOT NULL THEN 'fuel' WHEN m.id IS NOT NULL THEN 'maintenance' END AS auto_source",
            'FROM transactions t
               JOIN transaction_categories c ON c.company_id = t.company_id AND c.id = t.category_id
               JOIN payment_methods pm ON pm.id = t.payment_method_id
               LEFT JOIN buses b ON b.company_id = t.company_id AND b.id = t.bus_id
               LEFT JOIN routes r ON r.company_id = t.company_id AND r.id = t.route_id
               LEFT JOIN fuel_logs f ON f.company_id = t.company_id AND f.transaction_id = t.id
               LEFT JOIN maintenance_records m ON m.company_id = t.company_id AND m.transaction_id = t.id',
            implode(' AND ', $where),
            $params,
            't.transaction_date DESC, t.id DESC',
            $page,
            $perPage
        );
    }

    /**
     * Moyens de paiement actifs (table globale payment_methods), pour les listes déroulantes (Partie 2).
     *
     * @return list<array<string, mixed>>
     */
    public function paymentMethods(): array
    {
        return Database::select(
            'SELECT id, code, name FROM payment_methods WHERE is_active = 1 ORDER BY name ASC'
        );
    }

    /**
     * Crée une transaction manuelle.
     *
     * @param array<string, mixed> $data category_id, payment_method_id, amount, transaction_date (AAAA-MM-JJ local),
     *                                   description, reference, bus_id, route_id, departure_id (facultatifs)
     * @param int|null $actorId auteur explicite (défaut : $data['created_by'], puis Auth::id())
     * @throws BusinessRuleException FINANCE_INVALID, FINANCE_CATEGORY_TYPE_MISMATCH,
     *                               FINANCE_PAYMENT_METHOD_INVALID, FINANCE_PAYMENT_METHOD_INACTIVE,
     *                               FINANCE_ACTOR_REQUIRED, FINANCE_ACTOR_INVALID
     * @throws \App\Exceptions\NotFoundException catégorie, bus, ligne ou départ d'une autre entreprise
     */
    public function create(array $data, ?int $actorId = null): int
    {
        $actorId = $this->resolveActor($actorId, $data);
        $clean   = $this->normalize($data, $actorId);

        return $this->insert($clean);
    }

    /**
     * Modifie une transaction manuelle (jamais une transaction générée automatiquement).
     * L'auteur d'origine (created_by) est conservé.
     *
     * @param array<string, mixed> $data
     * @throws BusinessRuleException FINANCE_TRANSACTION_AUTO, FINANCE_INVALID, …
     */
    public function update(int $id, array $data, ?int $actorId = null): int
    {
        $old = $this->findOrFail($id);
        $this->assertManual($id);

        $merged = array_merge($old, $data);
        $clean  = $this->normalize($merged, (int) $old['created_by']);
        unset($clean['created_by']);

        return parent::update($id, $clean);
    }

    /**
     * Suppression logique d'une transaction manuelle.
     *
     * @throws BusinessRuleException FINANCE_TRANSACTION_AUTO
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);
        $this->assertManual($id);

        return parent::delete($id, $deletedBy);
    }

    /**
     * Une transaction est-elle générée automatiquement (plein ou maintenance terminée) ?
     * Les sources supprimées logiquement sont incluses : la liaison y est déjà débranchée
     * proprement par FinanceSyncService, mais le contrôle reste sûr dans tous les cas.
     */
    public function isAutoTransaction(int $id): bool
    {
        $row = Database::selectOne(
            "SELECT 1 AS found FROM fuel_logs WHERE company_id = ? AND transaction_id = ?
             UNION ALL
             SELECT 1 AS found FROM maintenance_records WHERE company_id = ? AND transaction_id = ? LIMIT 1",
            [$this->tenant->id(), $id, $this->tenant->id(), $id]
        );

        return $row !== null;
    }

    private function assertManual(int $id): void
    {
        if ($this->isAutoTransaction($id)) {
            throw new BusinessRuleException(
                'FINANCE_TRANSACTION_AUTO',
                'Cette transaction a été générée automatiquement à partir d\'un plein ou d\'une maintenance : modifiez directement cet enregistrement, la transaction sera resynchronisée.'
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return int id de l'utilisateur auteur, après contrôle d'appartenance à l'entreprise
     */
    private function resolveActor(?int $actorId, array $data): int
    {
        $actorId ??= isset($data['created_by']) && (int) $data['created_by'] > 0 ? (int) $data['created_by'] : null;
        $actorId ??= Auth::id();
        if ($actorId === null) {
            throw new BusinessRuleException(
                'FINANCE_ACTOR_REQUIRED',
                'Impossible d\'enregistrer la transaction : aucun utilisateur connecté (ou auteur) n\'a été fourni.'
            );
        }
        $user = Database::selectOne(
            'SELECT id FROM users WHERE company_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1',
            [$this->tenant->id(), $actorId]
        );
        if ($user === null) {
            throw new BusinessRuleException('FINANCE_ACTOR_INVALID', 'L\'auteur de la transaction n\'appartient pas à l\'entreprise.');
        }

        return $actorId;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, int $actorId): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('FINANCE_INVALID', $message);

        $categoryId = (int) ($data['category_id'] ?? 0);
        if ($categoryId <= 0) {
            throw $fail('La catégorie est obligatoire.');
        }
        $category = (new TransactionCategoryRepository($this->tenant))->findOrFail($categoryId);
        $type     = (string) $category['type'];
        if (isset($data['type']) && (string) $data['type'] !== '' && (string) $data['type'] !== $type) {
            throw new BusinessRuleException(
                'FINANCE_CATEGORY_TYPE_MISMATCH',
                'Le type de la transaction doit être celui de sa catégorie (' . ($type === 'income' ? 'recettes' : 'dépenses') . ').'
            );
        }

        $amount = $this->decimalOrNull($data['amount'] ?? null);
        if ($amount === null || $amount <= 0 || $amount > 9999999999.99) {
            throw $fail('Le montant doit être strictement positif.');
        }

        $date = $this->dateOrNull($data['transaction_date'] ?? null);
        if ($date === null) {
            throw $fail('La date de la transaction est obligatoire (AAAA-MM-JJ).');
        }

        $paymentId = (int) ($data['payment_method_id'] ?? 0);
        if ($paymentId <= 0) {
            throw $fail('Le moyen de paiement est obligatoire.');
        }
        $payment = Database::selectOne('SELECT id, is_active FROM payment_methods WHERE id = ? LIMIT 1', [$paymentId]);
        if ($payment === null) {
            throw new BusinessRuleException('FINANCE_PAYMENT_METHOD_INVALID', 'Moyen de paiement introuvable.');
        }
        if ((int) $payment['is_active'] !== 1) {
            throw new BusinessRuleException('FINANCE_PAYMENT_METHOD_INACTIVE', 'Ce moyen de paiement est désactivé.');
        }

        $busId       = (int) ($data['bus_id'] ?? 0);
        $routeId     = (int) ($data['route_id'] ?? 0);
        $departureId = (int) ($data['departure_id'] ?? 0);
        if ($busId > 0) {
            (new BusRepository($this->tenant))->findOrFail($busId);
        }
        if ($routeId > 0) {
            (new RouteRepository($this->tenant))->findOrFail($routeId);
        }
        if ($departureId > 0) {
            (new DepartureRepository($this->tenant))->findOrFail($departureId);
        }

        $description = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($description) > 500) {
            throw $fail('La description est limitée à 500 caractères.');
        }
        $reference = trim((string) ($data['reference'] ?? ''));
        if (mb_strlen($reference) > 100) {
            throw $fail('La référence est limitée à 100 caractères.');
        }

        return [
            'category_id'       => $categoryId,
            'type'              => $type,
            'payment_method_id' => $paymentId,
            'created_by'        => $actorId,
            'amount'            => $amount,
            'transaction_date'  => $date,
            'description'       => $description !== '' ? $description : null,
            'reference'         => $reference !== '' ? $reference : null,
            'bus_id'            => $busId > 0 ? $busId : null,
            'route_id'          => $routeId > 0 ? $routeId : null,
            'departure_id'      => $departureId > 0 ? $departureId : null,
        ];
    }
}
