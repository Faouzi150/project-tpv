<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use InvalidArgumentException;

/**
 * Classe de base abstraite pour toutes les requêtes métier des entreprises (tenants).
 *
 * Règles absolues :
 * 1. Reçoit le contexte Tenant immuable (ou le résout via Tenant::current()).
 * 2. Impose strictement et automatiquement `WHERE company_id = :company_id AND deleted_at IS NULL`
 *    sur toutes les lectures et écritures.
 * 3. Lève une NotFoundException (404) si une ressource appartient à une autre entreprise ou n'existe pas.
 * 4. Aucune fuite inter-entreprises n'est possible.
 */
abstract class TenantRepository
{
    protected Tenant $tenant;

    public function __construct(?Tenant $tenant = null)
    {
        $tenant ??= Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Contexte entreprise (Tenant) manquant.');
        }
        $this->tenant = $tenant;
    }

    /** Nom de la table SQL gérée par ce dépôt (ex. 'buses', 'drivers', 'stops'). */
    abstract protected function table(): string;

    public function tenantId(): int
    {
        return $this->tenant->id();
    }

    public function tenant(): Tenant
    {
        return $this->tenant;
    }

    /**
     * Recherche un enregistrement par son id pour l'entreprise courante.
     * Renvoie 404 si la ressource n'existe pas ou appartient à une autre entreprise.
     *
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    public function findOrFail(int $id): array
    {
        $row = $this->find($id);
        if ($row === null) {
            throw new NotFoundException('Ressource introuvable.');
        }
        return $row;
    }

    /**
     * Recherche un enregistrement par son id pour l'entreprise courante.
     * Renvoie null si inexistant ou appartenant à une autre entreprise (isolation totale).
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $sql = sprintf(
            'SELECT * FROM %s WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1',
            $this->escapeIdentifier($this->table())
        );
        return Database::selectOne($sql, [$id, $this->tenant->id()]);
    }

    /**
     * Liste tous les enregistrements actifs de l'entreprise courante avec filtres et pagination optionnels.
     *
     * @param array<string, mixed> $criteria colonnes additionnelles filtrées avec = (ex: ['status' => 'active'])
     * @param string|null          $orderBy  ex: 'created_at DESC'
     * @param int|null             $limit
     * @param int                  $offset
     * @return list<array<string, mixed>>
     */
    public function all(array $criteria = [], ?string $orderBy = null, ?int $limit = null, int $offset = 0): array
    {
        $where = ['company_id = ?', 'deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        foreach ($criteria as $col => $val) {
            $where[] = sprintf('%s = ?', $this->escapeIdentifier($col));
            $params[] = $val;
        }

        $sql = sprintf('SELECT * FROM %s WHERE %s', $this->escapeIdentifier($this->table()), implode(' AND ', $where));

        if ($orderBy !== null && $this->validateOrderBy($orderBy)) {
            $sql .= ' ORDER BY ' . $orderBy;
        }

        if ($limit !== null) {
            $sql .= sprintf(' LIMIT %d OFFSET %d', max(1, $limit), max(0, $offset));
        }

        return Database::select($sql, $params);
    }

    /**
     * Compte les enregistrements actifs de l'entreprise courante.
     *
     * @param array<string, mixed> $criteria
     */
    public function count(array $criteria = []): int
    {
        $where = ['company_id = ?', 'deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        foreach ($criteria as $col => $val) {
            $where[] = sprintf('%s = ?', $this->escapeIdentifier($col));
            $params[] = $val;
        }

        $sql = sprintf('SELECT COUNT(*) AS total FROM %s WHERE %s', $this->escapeIdentifier($this->table()), implode(' AND ', $where));
        $res = Database::selectOne($sql, $params);
        return (int) ($res['total'] ?? 0);
    }

    /**
     * Insère un enregistrement en garantissant que company_id est automatiquement positionné sur l'entreprise courante.
     *
     * @param array<string, mixed> $data
     * @return int id inséré
     */
    public function insert(array $data): int
    {
        // Obligation d'écraser company_id avec le tenant courant
        $data['company_id'] = $this->tenant->id();
        unset($data['deleted_at'], $data['deleted_by'], $data['id']);

        $columns = array_keys($data);
        $escapedColumns = array_map([$this, 'escapeIdentifier'], $columns);
        $placeholders = array_fill(0, count($columns), '?');

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->escapeIdentifier($this->table()),
            implode(', ', $escapedColumns),
            implode(', ', $placeholders)
        );

        return Database::insert($sql, array_values($data));
    }

    /**
     * Met à jour un enregistrement en garantissant l'étanchéité tenant.
     * Renvoie 404 si la ressource n'appartient pas à l'entreprise courante.
     *
     * @param int                  $id
     * @param array<string, mixed> $data
     * @return int nombre de lignes affectées
     * @throws NotFoundException
     */
    public function update(int $id, array $data): int
    {
        $this->findOrFail($id);

        unset($data['company_id'], $data['id'], $data['created_at'], $data['deleted_at'], $data['deleted_by']);
        if ($data === []) {
            return 0;
        }

        $sets = [];
        $params = [];
        foreach ($data as $col => $val) {
            $sets[] = sprintf('%s = ?', $this->escapeIdentifier($col));
            $params[] = $val;
        }

        $params[] = $id;
        $params[] = $this->tenant->id();

        $sql = sprintf(
            'UPDATE %s SET %s WHERE id = ? AND company_id = ? AND deleted_at IS NULL',
            $this->escapeIdentifier($this->table()),
            implode(', ', $sets)
        );

        return Database::execute($sql, $params);
    }

    /**
     * Suppression logique (soft-delete) obligatoire pour le multi-tenant.
     *
     * @param int      $id
     * @param int|null $deletedBy id de l'utilisateur supprimant (par défaut l'utilisateur connecté)
     * @return bool
     * @throws NotFoundException
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);
        $deletedBy ??= Auth::id();

        $sql = sprintf(
            'UPDATE %s SET deleted_at = CURRENT_TIMESTAMP, deleted_by = ? WHERE id = ? AND company_id = ? AND deleted_at IS NULL',
            $this->escapeIdentifier($this->table())
        );

        $affected = Database::execute($sql, [$deletedBy, $id, $this->tenant->id()]);
        return $affected > 0;
    }

    /**
     * Exécute une requête SELECT brute en garantissant l'injection du filtre tenant.
     *
     * @param string                   $sql
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    protected function select(string $sql, array $params = []): array
    {
        return Database::select($sql, $params);
    }

    /** Échappement strict des identifiants SQL (table / colonne) anti-injection. */
    protected function escapeIdentifier(string $identifier): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $identifier) !== 1) {
            throw new InvalidArgumentException('Identifiant SQL non sécurisé : ' . $identifier);
        }
        return '`' . $identifier . '`';
    }

    private function validateOrderBy(string $orderBy): bool
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\s+(?:ASC|DESC|asc|desc))?(?:,\s*[a-zA-Z_][a-zA-Z0-9_]*(?:\s+(?:ASC|DESC|asc|desc))?)*$/', trim($orderBy)) === 1;
    }
}
