<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;

/**
 * Catégories de transactions financières (transaction_categories) : recettes (« income ») et dépenses (« expense »).
 *
 * Les 8 catégories créées à l'activation de l'entreprise (AdminController) sont marquées is_system = 1 :
 * elles ne peuvent ni être renommées (leur nom exact sert à la liaison automatique carburant / maintenance,
 * voir FinanceSyncService), ni changer de type, ni être supprimées — FINANCE_CATEGORY_SYSTEM_LOCKED.
 * Une catégorie libre peut être renommée (sans doublon nom + type parmi les catégories actives) ; son type ne
 * peut changer que si aucune transaction ne l'a jamais utilisée (la FK composite (company_id, category_id, type)
 * de transactions l'interdirait sinon) ; elle ne peut être supprimée que si aucune transaction ne la référence.
 */
final class TransactionCategoryRepository extends TenantRepository
{
    use Paginates;

    public const TYPES = ['income', 'expense'];

    protected function table(): string
    {
        return 'transaction_categories';
    }

    /**
     * Liste paginée. $filters : type (income / expense), q (recherche dans le nom).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['c.company_id = ?', 'c.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $type = (string) ($filters['type'] ?? '');
        if (in_array($type, self::TYPES, true)) {
            $where[]  = 'c.type = ?';
            $params[] = $type;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]  = 'c.name LIKE ?';
            $params[] = $this->likeTerm($q);
        }

        return $this->paginate(
            'c.*',
            'FROM transaction_categories c',
            implode(' AND ', $where),
            $params,
            'c.type ASC, c.name ASC',
            $page,
            $perPage
        );
    }

    /**
     * Toutes les catégories actives d'un type (ou des deux types si $type est null), triées par nom.
     * Prépare les listes déroulantes des écrans Finances (Partie 2).
     *
     * @return list<array<string, mixed>>
     */
    public function allByType(?string $type = null): array
    {
        $where  = ['company_id = ?', 'deleted_at IS NULL'];
        $params = [$this->tenant->id()];
        if ($type !== null && in_array($type, self::TYPES, true)) {
            $where[]  = 'type = ?';
            $params[] = $type;
        }

        return Database::select(
            'SELECT * FROM transaction_categories WHERE ' . implode(' AND ', $where) . ' ORDER BY type ASC, name ASC',
            $params
        );
    }

    /**
     * Catégorie active par son nom exact et son type, ou null.
     *
     * @return array<string, mixed>|null
     */
    public function findByNameAndType(string $name, string $type): ?array
    {
        return Database::selectOne(
            'SELECT * FROM transaction_categories
              WHERE company_id = ? AND deleted_at IS NULL AND type = ? AND name = ? LIMIT 1',
            [$this->tenant->id(), $type, trim($name)]
        );
    }

    /**
     * Retrouve (ou crée) la catégorie de ce nom + type. Utilisé par la liaison automatique
     * (FinanceSyncService) pour les catégories « Carburant » et « Entretien & Réparations » :
     * INSERT IGNORE sur la clé (company_id, type, name_key) puis relecture, donc aucun doublon
     * même en cas d'appels concurrents. Les catégories créées ainsi sont marquées système.
     *
     * @return array<string, mixed>
     */
    public function findOrCreate(string $name, string $type, bool $system = true): array
    {
        $existing = $this->findByNameAndType($name, $type);
        if ($existing !== null) {
            return $existing;
        }
        Database::execute(
            'INSERT IGNORE INTO transaction_categories (company_id, name, type, is_system) VALUES (?, ?, ?, ?)',
            [$this->tenant->id(), trim($name), $type, $system ? 1 : 0]
        );
        $row = $this->findByNameAndType($name, $type);
        if ($row === null) {
            // Nom repris par une catégorie supprimée logiquement entre-temps : la clé générée est libre, on réessaie en insertion simple.
            $id = $this->insert([
                'name'      => trim($name),
                'type'      => $type,
                'is_system' => $system ? 1 : 0,
            ]);
            $row = $this->findOrFail($id);
        }
        return $row;
    }

    /**
     * Crée une catégorie libre (is_system = 0, imposé — seules les catégories d'activation sont système).
     *
     * @param array<string, mixed> $data name, type
     * @throws BusinessRuleException FINANCE_CATEGORY_INVALID, FINANCE_CATEGORY_DUPLICATE
     */
    public function create(array $data): int
    {
        $clean = $this->normalize($data);
        $this->assertNameAvailable($clean['name'], $clean['type'], null);

        return $this->insert($clean + ['is_system' => 0]);
    }

    /**
     * Modifie le nom et/ou le type d'une catégorie libre.
     *
     * @param array<string, mixed> $data
     * @throws BusinessRuleException FINANCE_CATEGORY_INVALID, FINANCE_CATEGORY_DUPLICATE,
     *                               FINANCE_CATEGORY_SYSTEM_LOCKED, FINANCE_CATEGORY_IN_USE
     */
    public function update(int $id, array $data): int
    {
        $old = $this->findOrFail($id);

        $newName = isset($data['name']) ? trim((string) $data['name']) : (string) $old['name'];
        $newType = isset($data['type']) ? (string) $data['type'] : (string) $old['type'];

        if ((int) $old['is_system'] === 1 && ($newName !== (string) $old['name'] || $newType !== (string) $old['type'])) {
            throw new BusinessRuleException(
                'FINANCE_CATEGORY_SYSTEM_LOCKED',
                'Une catégorie système ne peut pas être renommée ni changer de type : son nom sert à la liaison automatique des pleins et des maintenances.'
            );
        }

        $clean = $this->normalize(['name' => $newName, 'type' => $newType]);
        $this->assertNameAvailable($clean['name'], $clean['type'], $id);

        if ($clean['type'] !== (string) $old['type'] && $this->transactionCount($id) > 0) {
            throw new BusinessRuleException(
                'FINANCE_CATEGORY_IN_USE',
                'Le type de cette catégorie ne peut pas changer : des transactions l\'utilisent déjà.'
            );
        }

        return parent::update($id, $clean);
    }

    /**
     * Suppression logique d'une catégorie libre jamais utilisée par une transaction.
     *
     * @throws BusinessRuleException FINANCE_CATEGORY_SYSTEM_LOCKED, FINANCE_CATEGORY_IN_USE
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $old = $this->findOrFail($id);
        if ((int) $old['is_system'] === 1) {
            throw new BusinessRuleException('FINANCE_CATEGORY_SYSTEM_LOCKED', 'Une catégorie système ne peut pas être supprimée.');
        }
        if ($this->transactionCount($id) > 0) {
            throw new BusinessRuleException(
                'FINANCE_CATEGORY_IN_USE',
                'Cette catégorie est utilisée par des transactions : elle ne peut pas être supprimée.'
            );
        }

        return parent::delete($id, $deletedBy);
    }

    /** Nombre de transactions (même supprimées logiquement : la FK les référence toujours) rattachées à la catégorie. */
    private function transactionCount(int $categoryId): int
    {
        $row = Database::selectOne(
            'SELECT COUNT(*) AS total FROM transactions WHERE company_id = ? AND category_id = ?',
            [$this->tenant->id(), $categoryId]
        );

        return (int) ($row['total'] ?? 0);
    }

    private function assertNameAvailable(string $name, string $type, ?int $excludeId): void
    {
        $sql    = 'SELECT id FROM transaction_categories
                    WHERE company_id = ? AND deleted_at IS NULL AND type = ? AND name = ?';
        $params = [$this->tenant->id(), $type, $name];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        if (Database::selectOne($sql . ' LIMIT 1', $params) !== null) {
            throw new BusinessRuleException(
                'FINANCE_CATEGORY_DUPLICATE',
                sprintf('Une catégorie %s du nom « %s » existe déjà.', $type === 'income' ? 'de recettes' : 'de dépenses', $name)
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{name: string, type: string}
     */
    private function normalize(array $data): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('FINANCE_CATEGORY_INVALID', $message);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw $fail('Le nom de la catégorie est obligatoire (100 caractères maximum).');
        }
        $type = (string) ($data['type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            throw $fail('Le type de la catégorie est invalide (recettes ou dépenses).');
        }

        return ['name' => $name, 'type' => $type];
    }
}
