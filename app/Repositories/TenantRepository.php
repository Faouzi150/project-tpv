<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use InvalidArgumentException;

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

    abstract protected function table(): string;

    public function tenantId(): int
    {
        return $this->tenant->id();
    }

    public function tenant(): Tenant
    {
        return $this->tenant;
    }

    public function findOrFail(int $id): array
    {
        $row = $this->find($id);
        if ($row === null) {
            throw new NotFoundException('Ressource introuvable.');
        }
        return $row;
    }

    public function find(int $id): ?array
    {
        $sql = sprintf(
            'SELECT * FROM %s WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1',
            $this->escapeIdentifier($this->table())
        );
        return Database::selectOne($sql, [$id, $this->tenant->id()]);
    }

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

    public function insert(array $data): int
    {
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

    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);
        $deletedBy ??= Auth::id();

        $sql = sprintf(
            'UPDATE %s SET deleted_at = CURRENT_TIMESTAMP, deleted_by = ? WHERE id = ? AND company_id = ? AND deleted_at IS NULL',
            $this->escapeIdentifier($this->table())
        );

        return Database::execute($sql, [$deletedBy, $id, $this->tenant->id()]) > 0;
    }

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
