<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Auth;
use App\Core\Database;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use InvalidArgumentException;

/**
 * Classe d'accès aux données pour les tables globales de la plateforme (sans company_id),
 * telles que `plans`, `companies`, `roles`, `permissions`, etc.
 * Réservée aux administrateurs de la plateforme (/admin).
 */
abstract class PlatformRepository
{
    public function __construct()
    {
        $user = Auth::user();
        if ($user === null || !$user->isPlatform()) {
            throw new ForbiddenException('Accès réservé au personnel de la plateforme.');
        }
    }

    /** Nom de la table globale (ex: 'plans', 'companies', 'roles'). */
    abstract protected function table(): string;

    /** Indique si la table dispose des colonnes de suppression logique (deleted_at, deleted_by). */
    protected function usesSoftDeletes(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    public function findOrFail(int $id): array
    {
        $row = $this->find($id);
        if ($row === null) {
            throw new NotFoundException('Ressource plateforme introuvable.');
        }
        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $where = ['id = ?'];
        if ($this->usesSoftDeletes()) {
            $where[] = 'deleted_at IS NULL';
        }
        $sql = sprintf('SELECT * FROM %s WHERE %s LIMIT 1', $this->escapeIdentifier($this->table()), implode(' AND ', $where));
        return Database::selectOne($sql, [$id]);
    }

    /**
     * @param array<string, mixed> $criteria
     * @return list<array<string, mixed>>
     */
    public function all(array $criteria = [], ?string $orderBy = null, ?int $limit = null, int $offset = 0): array
    {
        $where = [];
        $params = [];

        if ($this->usesSoftDeletes()) {
            $where[] = 'deleted_at IS NULL';
        }

        foreach ($criteria as $col => $val) {
            $where[] = sprintf('%s = ?', $this->escapeIdentifier($col));
            $params[] = $val;
        }

        $whereClause = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $sql = sprintf('SELECT * FROM %s%s', $this->escapeIdentifier($this->table()), $whereClause);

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
        $where = [];
        $params = [];

        if ($this->usesSoftDeletes()) {
            $where[] = 'deleted_at IS NULL';
        }

        foreach ($criteria as $col => $val) {
            $where[] = sprintf('%s = ?', $this->escapeIdentifier($col));
            $params[] = $val;
        }

        $whereClause = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $sql = sprintf('SELECT COUNT(*) AS total FROM %s%s', $this->escapeIdentifier($this->table()), $whereClause);
        $res = Database::selectOne($sql, $params);
        return (int) ($res['total'] ?? 0);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        unset($data['id'], $data['deleted_at'], $data['deleted_by']);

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
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): int
    {
        $this->findOrFail($id);

        unset($data['id'], $data['created_at'], $data['deleted_at'], $data['deleted_by']);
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

        $where = ['id = ?'];
        if ($this->usesSoftDeletes()) {
            $where[] = 'deleted_at IS NULL';
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            $this->escapeIdentifier($this->table()),
            implode(', ', $sets),
            implode(' AND ', $where)
        );

        return Database::execute($sql, $params);
    }

    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);
        $deletedBy ??= Auth::id();

        if ($this->usesSoftDeletes()) {
            $sql = sprintf(
                'UPDATE %s SET deleted_at = CURRENT_TIMESTAMP, deleted_by = ? WHERE id = ? AND deleted_at IS NULL',
                $this->escapeIdentifier($this->table())
            );
            return Database::execute($sql, [$deletedBy, $id]) > 0;
        }

        $sql = sprintf('DELETE FROM %s WHERE id = ?', $this->escapeIdentifier($this->table()));
        return Database::execute($sql, [$id]) > 0;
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
