<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;

/**
 * Arrêts de l'entreprise courante.
 * Unicité (nom, ville) parmi les arrêts non supprimés : uq_stops_name_city (colonne générée stop_key).
 * Lecture / modification / ajout : méthodes héritées de TenantRepository (find, findOrFail, all, count, insert, update).
 */
final class StopRepository extends TenantRepository
{
    use Paginates;

    protected function table(): string
    {
        return 'stops';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByCity(string $city): array
    {
        return $this->all(['city' => $city], 'name ASC');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByNameCity(string $name, string $city, ?int $excludeId = null): ?array
    {
        $sql    = 'SELECT * FROM stops WHERE company_id = ? AND name = ? AND city = ? AND deleted_at IS NULL';
        $params = [$this->tenant->id(), $name, $city];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        return Database::selectOne($sql . ' LIMIT 1', $params);
    }

    /**
     * Liste paginée. $filters : 'q' (nom, ville, adresse) et 'city' (ville exacte).
     * Chaque arrêt porte 'routes_count' : nombre de lignes (non supprimées) qui le desservent.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['s.company_id = ?', 's.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $city = trim((string) ($filters['city'] ?? ''));
        if ($city !== '') {
            $where[]  = 's.city = ?';
            $params[] = $city;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like    = $this->likeTerm($q);
            $where[] = '(s.name LIKE ? OR s.city LIKE ? OR s.address LIKE ?)';
            array_push($params, $like, $like, $like);
        }

        return $this->paginate(
            "s.*, (SELECT COUNT(DISTINCT rs.route_id) FROM route_stops rs
                     JOIN routes r ON r.company_id = rs.company_id AND r.id = rs.route_id AND r.deleted_at IS NULL
                    WHERE rs.company_id = s.company_id AND rs.stop_id = s.id) AS routes_count",
            'FROM stops s',
            implode(' AND ', $where),
            $params,
            's.city ASC, s.name ASC',
            $page,
            $perPage
        );
    }

    /** Nombre de lignes non supprimées qui passent par cet arrêt. */
    public function usageCount(int $id): int
    {
        $row = Database::selectOne(
            'SELECT COUNT(DISTINCT rs.route_id) AS n
               FROM route_stops rs
               JOIN routes r ON r.company_id = rs.company_id AND r.id = rs.route_id AND r.deleted_at IS NULL
              WHERE rs.company_id = ? AND rs.stop_id = ?',
            [$this->tenant->id(), $id]
        );
        return (int) ($row['n'] ?? 0);
    }

    /**
     * Suppression logique, refusée tant qu'une ligne dessert l'arrêt.
     *
     * @throws BusinessRuleException STOP_IN_USE
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);
        $routes = $this->usageCount($id);
        if ($routes > 0) {
            throw new BusinessRuleException(
                'STOP_IN_USE',
                sprintf('Cet arrêt est desservi par %d ligne(s) : retirez-le de ces lignes avant de le supprimer.', $routes)
            );
        }
        return parent::delete($id, $deletedBy);
    }
}
