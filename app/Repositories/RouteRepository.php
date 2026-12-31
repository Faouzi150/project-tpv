<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;

/**
 * Lignes (routes) de l'entreprise courante et leur itinéraire ordonné (table route_stops).
 *
 * route_stops n'a ni id ni suppression logique : clé (route_id, stop_order). L'itinéraire est donc
 * toujours remplacé en bloc par replaceStops(), dans une transaction.
 * Une ligne ne peut être active qu'avec au moins 2 arrêts (règle applicative).
 */
final class RouteRepository extends TenantRepository
{
    use Paginates;

    public const STATUSES = ['draft', 'active', 'inactive'];
    public const MAX_STOPS = 60;

    protected function table(): string
    {
        return 'routes';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code, ?int $excludeId = null): ?array
    {
        $sql    = 'SELECT * FROM routes WHERE company_id = ? AND code = ? AND deleted_at IS NULL';
        $params = [$this->tenant->id(), $code];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        return Database::selectOne($sql . ' LIMIT 1', $params);
    }

    /**
     * Liste paginée. $filters : 'q' (code, nom) et 'status'. Chaque ligne porte 'stops_count'.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['r.company_id = ?', 'r.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $where[]  = 'r.status = ?';
            $params[] = $status;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like    = $this->likeTerm($q);
            $where[] = '(r.code LIKE ? OR r.name LIKE ?)';
            array_push($params, $like, $like);
        }

        return $this->paginate(
            'r.*, (SELECT COUNT(*) FROM route_stops rs WHERE rs.company_id = r.company_id AND rs.route_id = r.id) AS stops_count',
            'FROM routes r',
            implode(' AND ', $where),
            $params,
            'r.code ASC',
            $page,
            $perPage
        );
    }

    /**
     * Crée une ligne. Elle naît toujours en brouillon : sans arrêts, elle ne peut pas être active.
     *
     * @param array<string, mixed> $data code, name, distance_km, duration_min
     */
    public function create(array $data): int
    {
        $data['status'] = 'draft';
        return $this->insert($data);
    }

    /**
     * Itinéraire ordonné de la ligne.
     *
     * @return list<array<string, mixed>> stop_order, stop_id, offset_minutes, distance_from_start_km, name, city
     */
    public function stops(int $routeId): array
    {
        return Database::select(
            'SELECT rs.stop_order, rs.stop_id, rs.offset_minutes, rs.distance_from_start_km, s.name, s.city
               FROM route_stops rs
               JOIN stops s ON s.company_id = rs.company_id AND s.id = rs.stop_id
              WHERE rs.company_id = ? AND rs.route_id = ?
              ORDER BY rs.stop_order',
            [$this->tenant->id(), $routeId]
        );
    }

    public function stopCount(int $routeId): int
    {
        $row = Database::selectOne(
            'SELECT COUNT(*) AS n FROM route_stops WHERE company_id = ? AND route_id = ?',
            [$this->tenant->id(), $routeId]
        );
        return (int) ($row['n'] ?? 0);
    }

    /**
     * Remplace l'itinéraire. L'ordre du tableau fixe stop_order (1, 2, 3…).
     * Règles : 2 à MAX_STOPS arrêts de l'entreprise (non supprimés) ; le 1er arrêt à 0 min / 0 km ;
     * minutes et kilomètres croissants ; jamais deux fois le même arrêt de suite (une boucle reste possible) ;
     * le dernier arrêt ne dépasse ni la durée ni la distance de la ligne.
     *
     * @param list<array{stop_id: int|string, offset_minutes: int|string, distance_from_start_km: int|float|string}> $stops
     * @throws BusinessRuleException ROUTE_STOPS_INVALID
     */
    public function replaceStops(int $routeId, array $stops): void
    {
        $route = $this->findOrFail($routeId);
        $rows  = $this->normalizeStops($route, array_values($stops));

        Database::transaction(function () use ($routeId, $rows): void {
            $company = $this->tenant->id();
            Database::execute('DELETE FROM route_stops WHERE company_id = ? AND route_id = ?', [$company, $routeId]);

            foreach ($rows as $i => $row) {
                Database::execute(
                    'INSERT INTO route_stops (company_id, route_id, stop_order, stop_id, offset_minutes, distance_from_start_km)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$company, $routeId, $i + 1, $row['stop_id'], $row['offset_minutes'], $row['distance']]
                );
            }
        });
    }

    /**
     * Modification d'une ligne avec contrôle de cohérence.
     *
     * @param array<string, mixed> $data
     * @throws BusinessRuleException ROUTE_NEEDS_STOPS, ROUTE_METRICS_TOO_SHORT
     */
    public function update(int $id, array $data): int
    {
        $route    = $this->findOrFail($id);
        $status   = (string) ($data['status'] ?? $route['status']);
        $distance = (float) ($data['distance_km'] ?? $route['distance_km']);
        $duration = (int) ($data['duration_min'] ?? $route['duration_min']);
        $stops    = $this->stops($id);

        if ($status === 'active' && count($stops) < 2) {
            throw new BusinessRuleException('ROUTE_NEEDS_STOPS', 'Une ligne doit comporter au moins 2 arrêts pour être activée.');
        }
        if ($stops !== []) {
            $last = $stops[count($stops) - 1];
            if ((int) $last['offset_minutes'] > $duration || (float) $last['distance_from_start_km'] > $distance + 0.005) {
                throw new BusinessRuleException(
                    'ROUTE_METRICS_TOO_SHORT',
                    'La durée ou la distance de la ligne est inférieure à celle de son dernier arrêt : corrigez d\'abord l\'itinéraire.'
                );
            }
        }

        return parent::update($id, $data);
    }

    /**
     * Suppression logique, refusée tant que la ligne a des services ou des départs à venir/en cours.
     *
     * @throws BusinessRuleException ROUTE_IN_USE
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);
        $company = $this->tenant->id();

        $services = (int) (Database::selectOne(
            'SELECT COUNT(*) AS n FROM services WHERE company_id = ? AND route_id = ? AND deleted_at IS NULL',
            [$company, $id]
        )['n'] ?? 0);
        $departures = (int) (Database::selectOne(
            "SELECT COUNT(*) AS n FROM departures
              WHERE company_id = ? AND route_id = ? AND deleted_at IS NULL AND status IN ('planned', 'assigned', 'in_progress')",
            [$company, $id]
        )['n'] ?? 0);

        if ($services > 0 || $departures > 0) {
            throw new BusinessRuleException(
                'ROUTE_IN_USE',
                sprintf(
                    'Cette ligne a %d service(s) et %d départ(s) non terminés : supprimez-les ou annulez-les d\'abord. ' .
                    'Astuce : la liste des départs est filtrée à partir d\'aujourd\'hui par défaut ; videz le champ « Du » pour voir aussi les départs passés.',
                    $services,
                    $departures
                )
            );
        }
        return parent::delete($id, $deletedBy);
    }

    /**
     * @param array<string, mixed> $route
     * @param list<array<string, mixed>> $stops
     * @return list<array{stop_id: int, offset_minutes: int, distance: float}>
     */
    private function normalizeStops(array $route, array $stops): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('ROUTE_STOPS_INVALID', $message);

        $n = count($stops);
        if ($n < 2) {
            throw $fail('Une ligne doit comporter au moins 2 arrêts.');
        }
        if ($n > self::MAX_STOPS) {
            throw $fail(sprintf('Une ligne ne peut pas dépasser %d arrêts.', self::MAX_STOPS));
        }

        $rows = [];
        foreach ($stops as $i => $s) {
            $pos = $i + 1;
            if (!isset($s['stop_id'], $s['offset_minutes'], $s['distance_from_start_km'])
                || !is_numeric($s['stop_id']) || !is_numeric($s['offset_minutes']) || !is_numeric($s['distance_from_start_km'])) {
                throw $fail("Arrêt n°{$pos} : arrêt, délai et distance sont obligatoires et numériques.");
            }
            $offset   = (int) $s['offset_minutes'];
            $distance = round((float) $s['distance_from_start_km'], 2);
            if ((int) $s['stop_id'] <= 0 || $offset < 0 || $offset > 65535 || $distance < 0 || $distance > 999999.99) {
                throw $fail("Arrêt n°{$pos} : valeurs hors limites.");
            }
            $rows[] = ['stop_id' => (int) $s['stop_id'], 'offset_minutes' => $offset, 'distance' => $distance];
        }

        if ($rows[0]['offset_minutes'] !== 0 || $rows[0]['distance'] !== 0.0) {
            throw $fail('Le premier arrêt est le point de départ : délai 0 min et distance 0 km.');
        }
        for ($i = 1; $i < $n; $i++) {
            if ($rows[$i]['stop_id'] === $rows[$i - 1]['stop_id']) {
                throw $fail('Un arrêt ne peut pas être répété deux fois de suite.');
            }
            if ($rows[$i]['offset_minutes'] < $rows[$i - 1]['offset_minutes'] || $rows[$i]['distance'] < $rows[$i - 1]['distance']) {
                throw $fail('Les délais et les distances doivent croître d\'un arrêt au suivant.');
            }
        }

        $last = $rows[$n - 1];
        if ($last['offset_minutes'] > (int) $route['duration_min'] || $last['distance'] > (float) $route['distance_km'] + 0.005) {
            throw $fail('Le dernier arrêt dépasse la durée ou la distance de la ligne.');
        }

        $ids = array_values(array_unique(array_column($rows, 'stop_id')));
        $in  = implode(', ', array_fill(0, count($ids), '?'));
        $found = Database::select(
            "SELECT id FROM stops WHERE company_id = ? AND deleted_at IS NULL AND id IN ({$in})",
            array_merge([$this->tenant->id()], $ids)
        );
        if (count($found) !== count($ids)) {
            throw $fail('Un des arrêts n\'existe pas dans votre entreprise (ou a été supprimé).');
        }

        return $rows;
    }
}
