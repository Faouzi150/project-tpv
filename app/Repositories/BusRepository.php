<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Bus de l'entreprise courante.
 * Lecture / modification / suppression logique : méthodes héritées de TenantRepository
 * (find, findOrFail, all, count, update, delete).
 * Ajout : utiliser create() (contrôle du quota) ; insert() hérité n'applique PAS le quota.
 */
final class BusRepository extends TenantRepository
{
    /** Valeurs de l'ENUM buses.status */
    public const STATUSES = ['active', 'maintenance', 'out_of_service', 'sold'];

    protected function table(): string
    {
        return 'buses';
    }

    /**
     * Recherche un bus par plaque dans l'entreprise (hors supprimés).
     * $excludeId : ignore ce bus (utile à la modification pour ne pas se heurter à soi-même).
     *
     * @return array<string, mixed>|null
     */
    public function findByPlate(string $plate, ?int $excludeId = null): ?array
    {
        $sql    = 'SELECT * FROM buses WHERE company_id = ? AND plate_number = ? AND deleted_at IS NULL';
        $params = [$this->tenant->id(), $plate];

        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }

        return Database::selectOne($sql . ' LIMIT 1', $params);
    }

    /**
     * Liste paginée avec filtres.
     * $filters : 'status' (une des STATUSES) et 'q' (plaque, n° de flotte, marque, modèle).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        $where  = ['company_id = ?', 'deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[]  = 'status = ?';
            $params[] = $status;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like    = '%' . addcslashes($q, '\\%_') . '%';
            $where[] = '(plate_number LIKE ? OR fleet_number LIKE ? OR brand LIKE ? OR model LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $where);

        $row   = Database::selectOne("SELECT COUNT(*) AS total FROM buses WHERE {$whereSql}", $params);
        $total = (int) ($row['total'] ?? 0);

        $items = Database::select(
            sprintf(
                'SELECT * FROM buses WHERE %s ORDER BY plate_number ASC LIMIT %d OFFSET %d',
                $whereSql,
                $perPage,
                ($page - 1) * $perPage
            ),
            $params
        );

        return [
            'items'   => $items,
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
            'pages'   => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * Ajoute un bus en respectant le plafond max_buses de l'abonnement ouvert.
     *
     * @param array<string, mixed> $data
     * @return int id du bus créé
     * @throws \App\Exceptions\QuotaExceededException
     */
    public function create(array $data): int
    {
        return (new SubscriptionRepository($this->tenant))->insertWithinQuota(
            'buses',
            fn (): int => $this->count(),
            fn (): int => $this->insert($data),
        );
    }
}
