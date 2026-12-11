<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Chauffeurs de l'entreprise courante.
 * Lecture / modification / suppression logique : méthodes héritées de TenantRepository.
 * Ajout : utiliser create() (contrôle du quota) ; insert() hérité n'applique PAS le quota.
 */
final class DriverRepository extends TenantRepository
{
    /** Valeurs de l'ENUM drivers.status */
    public const STATUSES = ['active', 'on_leave', 'suspended', 'left'];

    protected function table(): string
    {
        return 'drivers';
    }

    /**
     * Recherche un chauffeur par n° de permis dans l'entreprise (hors supprimés).
     * $excludeId : ignore ce chauffeur (modification).
     *
     * @return array<string, mixed>|null
     */
    public function findByLicense(string $license, ?int $excludeId = null): ?array
    {
        $sql    = 'SELECT * FROM drivers WHERE company_id = ? AND license_number = ? AND deleted_at IS NULL';
        $params = [$this->tenant->id(), $license];

        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }

        return Database::selectOne($sql . ' LIMIT 1', $params);
    }

    /**
     * Liste paginée avec filtres.
     * $filters : 'status' (une des STATUSES) et 'q' (prénom, nom, permis, téléphone).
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
            $where[] = '(first_name LIKE ? OR last_name LIKE ? OR license_number LIKE ? OR phone LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $where);

        $row   = Database::selectOne("SELECT COUNT(*) AS total FROM drivers WHERE {$whereSql}", $params);
        $total = (int) ($row['total'] ?? 0);

        $items = Database::select(
            sprintf(
                'SELECT * FROM drivers WHERE %s ORDER BY last_name ASC, first_name ASC LIMIT %d OFFSET %d',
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
     * Ajoute un chauffeur en respectant le plafond max_drivers de l'abonnement ouvert.
     * Champs obligatoires en base : first_name, last_name, license_number, license_expires_on.
     *
     * @param array<string, mixed> $data
     * @return int id du chauffeur créé
     * @throws \App\Exceptions\QuotaExceededException
     */
    public function create(array $data): int
    {
        return (new SubscriptionRepository($this->tenant))->insertWithinQuota(
            'drivers',
            fn (): int => $this->count(),
            fn (): int => $this->insert($data),
        );
    }
}
