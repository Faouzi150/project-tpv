<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Départs (trajets) de l'entreprise courante.
 *
 * Heures : scheduled_* / actual_* sont stockés en UTC ; service_date (jour d'exploitation) en heure locale
 * de l'entreprise. window() convertit « date locale + heure locale » en créneau UTC.
 *
 * Ce repository ne gère PAS l'affectation du bus et des chauffeurs (conflits, verrous) : voir
 * App\Services\DepartureService. update() hérité reste disponible mais les triggers de triggers.sql
 * contrôlent de toute façon les conflits ; préférez les méthodes métier ci-dessous.
 */
final class DepartureRepository extends TenantRepository
{
    use Paginates;

    public const STATUSES = ['planned', 'assigned', 'in_progress', 'completed', 'cancelled'];
    public const MAX_GENERATION_DAYS = 92;

    protected function table(): string
    {
        return 'departures';
    }

    /**
     * Liste paginée, du plus proche au plus lointain.
     * $filters : date_from / date_to (AAAA-MM-JJ, sur service_date), status, route_id, bus_id, unassigned (bus non affecté).
     * Chaque départ porte route_code, route_name, plate_number et primary_driver_name.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['d.company_id = ?', 'd.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $from = $this->validDate($filters['date_from'] ?? null);
        if ($from !== null) {
            $where[]  = 'd.service_date >= ?';
            $params[] = $from;
        }
        $to = $this->validDate($filters['date_to'] ?? null);
        if ($to !== null) {
            $where[]  = 'd.service_date <= ?';
            $params[] = $to;
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $where[]  = 'd.status = ?';
            $params[] = $status;
        }
        $routeId = (int) ($filters['route_id'] ?? 0);
        if ($routeId > 0) {
            $where[]  = 'd.route_id = ?';
            $params[] = $routeId;
        }
        $busId = (int) ($filters['bus_id'] ?? 0);
        if ($busId > 0) {
            $where[]  = 'd.bus_id = ?';
            $params[] = $busId;
        }
        if (!empty($filters['unassigned'])) {
            $where[] = 'd.bus_id IS NULL';
        }

        return $this->paginate(
            "d.*, r.code AS route_code, r.name AS route_name, b.plate_number,
             (SELECT CONCAT(dr.last_name, ' ', dr.first_name)
                FROM departure_drivers dd
                JOIN drivers dr ON dr.company_id = dd.company_id AND dr.id = dd.driver_id
               WHERE dd.company_id = d.company_id AND dd.departure_id = d.id AND dd.duty = 'primary'
               LIMIT 1) AS primary_driver_name",
            'FROM departures d
               JOIN routes r ON r.company_id = d.company_id AND r.id = d.route_id
               LEFT JOIN buses b ON b.company_id = d.company_id AND b.id = d.bus_id',
            implode(' AND ', $where),
            $params,
            'd.scheduled_departure_at ASC, d.id ASC',
            $page,
            $perPage
        );
    }

    /**
     * Équipage du départ : principal d'abord.
     *
     * @return list<array<string, mixed>> duty, driver_id, first_name, last_name, phone
     */
    public function crew(int $departureId): array
    {
        return Database::select(
            "SELECT dd.duty, dd.driver_id, dr.first_name, dr.last_name, dr.phone
               FROM departure_drivers dd
               JOIN drivers dr ON dr.company_id = dd.company_id AND dr.id = dd.driver_id
              WHERE dd.company_id = ? AND dd.departure_id = ?
              ORDER BY dd.duty = 'primary' DESC, dr.last_name, dr.first_name",
            [$this->tenant->id(), $departureId]
        );
    }

    /**
     * Le départ avec 'route', 'bus' (ou null) et 'crew'.
     *
     * @return array<string, mixed>
     */
    public function findDetailed(int $id): array
    {
        $dep   = $this->findOrFail($id);
        $route = Database::selectOne(
            'SELECT id, code, name, distance_km, duration_min FROM routes WHERE company_id = ? AND id = ?',
            [$this->tenant->id(), $dep['route_id']]
        );
        $bus = $dep['bus_id'] === null ? null : Database::selectOne(
            'SELECT id, plate_number, fleet_number, brand, model, seats, status FROM buses WHERE company_id = ? AND id = ?',
            [$this->tenant->id(), $dep['bus_id']]
        );

        $dep['route'] = $route;
        $dep['bus']   = $bus;
        $dep['crew']  = $this->crew($id);
        return $dep;
    }

    /**
     * Convertit « jour d'exploitation + heure locale » en créneau UTC.
     *
     * @return array{0: string, 1: string} [début UTC, fin UTC] au format Y-m-d H:i:s
     * @throws BusinessRuleException DEPARTURE_INVALID_DATE
     */
    public function window(string $serviceDate, string $time, int $durationMin): array
    {
        $time  = strlen($time) === 5 ? $time . ':00' : $time;
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $serviceDate . ' ' . $time, new DateTimeZone($this->tenant->timezone()));

        if ($local === false || $local->format('Y-m-d H:i:s') !== $serviceDate . ' ' . $time || $durationMin <= 0) {
            throw new BusinessRuleException('DEPARTURE_INVALID_DATE', 'Date, heure ou durée du départ invalide.');
        }

        $start = $local->setTimezone(new DateTimeZone('UTC'));
        $end   = $start->modify(sprintf('+%d minutes', $durationMin));
        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /**
     * Crée un départ ponctuel (hors service récurrent), non affecté, statut « planned ».
     * L'arrivée = départ + durée de la ligne (ou $durationMin).
     *
     * @throws BusinessRuleException ROUTE_NOT_ACTIVE, DEPARTURE_INVALID_DATE
     */
    public function createOneOff(int $routeId, string $serviceDate, string $departureTime, ?int $durationMin = null, ?string $notes = null): int
    {
        $route = (new RouteRepository($this->tenant))->findOrFail($routeId);
        if ($route['status'] !== 'active') {
            throw new BusinessRuleException('ROUTE_NOT_ACTIVE', 'Seule une ligne active peut recevoir des départs.');
        }

        [$start, $end] = $this->window($serviceDate, $departureTime, $durationMin ?? (int) $route['duration_min']);

        return $this->insert([
            'route_id'               => $routeId,
            'service_id'             => null,
            'bus_id'                 => null,
            'service_date'           => $serviceDate,
            'scheduled_departure_at' => $start,
            'scheduled_arrival_at'   => $end,
            'status'                 => 'planned',
            'notes'                  => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 1000) : null,
        ]);
    }

    /**
     * Génère les départs d'un service entre deux dates (incluses), limitées à sa période de validité
     * et à MAX_GENERATION_DAYS jours. Les jours qui ont déjà un départ de ce service sont ignorés :
     * on peut relancer sans créer de doublon.
     *
     * @return array{created: int, skipped: int, dates: list<string>}
     * @throws BusinessRuleException SERVICE_INACTIVE, ROUTE_NOT_ACTIVE, GENERATION_RANGE
     */
    public function generateFromService(int $serviceId, string $fromDate, string $toDate): array
    {
        $services = new ServiceRepository($this->tenant);
        $service  = $services->findOrFail($serviceId);
        $route    = (new RouteRepository($this->tenant))->findOrFail((int) $service['route_id']);

        if ((int) $service['is_active'] !== 1) {
            throw new BusinessRuleException('SERVICE_INACTIVE', 'Ce service est inactif : activez-le avant de générer des départs.');
        }
        if ($route['status'] !== 'active') {
            throw new BusinessRuleException('ROUTE_NOT_ACTIVE', 'Seule une ligne active peut recevoir des départs.');
        }

        $from = $this->validDate($fromDate);
        $to   = $this->validDate($toDate);
        if ($from === null || $to === null || $to < $from) {
            throw new BusinessRuleException('GENERATION_RANGE', 'Période de génération invalide (AAAA-MM-JJ, début avant fin).');
        }

        // limitation à la validité du service
        if ($from < $service['valid_from']) {
            $from = (string) $service['valid_from'];
        }
        if ($service['valid_to'] !== null && $to > $service['valid_to']) {
            $to = (string) $service['valid_to'];
        }

        $cursor = new DateTimeImmutable($from);
        $end    = new DateTimeImmutable($to);
        if ($end < $cursor) {
            return ['created' => 0, 'skipped' => 0, 'dates' => []];
        }
        if ((int) $cursor->diff($end)->days + 1 > self::MAX_GENERATION_DAYS) {
            throw new BusinessRuleException('GENERATION_RANGE', sprintf('La période de génération est limitée à %d jours.', self::MAX_GENERATION_DAYS));
        }

        $weekdays = array_flip($services->days($serviceId));
        $existing = [];
        foreach (Database::select(
            'SELECT service_date FROM departures WHERE company_id = ? AND service_id = ? AND deleted_at IS NULL AND service_date BETWEEN ? AND ?',
            [$this->tenant->id(), $serviceId, $from, $to]
        ) as $row) {
            $existing[(string) $row['service_date']] = true;
        }

        $toCreate = [];
        $skipped  = 0;
        for ($d = $cursor; $d <= $end; $d = $d->modify('+1 day')) {
            if (!isset($weekdays[(int) $d->format('N')])) {
                continue;
            }
            $date = $d->format('Y-m-d');
            if (isset($existing[$date])) {
                $skipped++;
                continue;
            }
            $toCreate[] = $date;
        }

        if ($toCreate !== []) {
            Database::transaction(function () use ($toCreate, $service, $route): void {
                foreach ($toCreate as $date) {
                    [$start, $stop] = $this->window($date, (string) $service['departure_time'], (int) $route['duration_min']);
                    $this->insert([
                        'route_id'               => (int) $service['route_id'],
                        'service_id'             => (int) $service['id'],
                        'bus_id'                 => null,
                        'service_date'           => $date,
                        'scheduled_departure_at' => $start,
                        'scheduled_arrival_at'   => $stop,
                        'status'                 => 'planned',
                    ]);
                }
            });
        }

        return ['created' => count($toCreate), 'skipped' => $skipped, 'dates' => $toCreate];
    }

    /**
     * Annule un départ « planned » ou « assigned » (le bus et l'équipage restent notés mais ne comptent plus
     * dans les conflits). Le motif est ajouté aux notes.
     *
     * @throws BusinessRuleException DEPARTURE_STATE
     */
    public function cancel(int $id, ?string $reason = null): void
    {
        $dep = $this->findOrFail($id);
        if (!in_array($dep['status'], ['planned', 'assigned'], true)) {
            throw new BusinessRuleException('DEPARTURE_STATE', 'Seul un départ planifié ou affecté peut être annulé.');
        }

        $notes = $dep['notes'];
        if ($reason !== null && trim($reason) !== '') {
            $notes = mb_substr(trim(($notes !== null ? $notes . "\n" : '') . 'Annulé : ' . trim($reason)), 0, 1000);
        }
        $this->update($id, ['status' => 'cancelled', 'notes' => $notes]);
    }

    /**
     * Départ effectif : « assigned » -> « in_progress », heure réelle = maintenant.
     *
     * @throws BusinessRuleException DEPARTURE_STATE
     */
    public function start(int $id): void
    {
        $dep = $this->findOrFail($id);
        if ($dep['status'] !== 'assigned') {
            throw new BusinessRuleException('DEPARTURE_STATE', 'Seul un départ affecté (bus et chauffeur principal) peut démarrer.');
        }
        $this->update($id, ['status' => 'in_progress', 'actual_departure_at' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Arrivée : « in_progress » -> « completed », heure réelle = maintenant.
     * Règle applicative : passagers <= places du bus.
     *
     * @throws BusinessRuleException DEPARTURE_STATE, CAPACITY_EXCEEDED, PASSENGERS_INVALID
     */
    public function complete(int $id, ?int $passengers = null): void
    {
        $dep = $this->findOrFail($id);
        if ($dep['status'] !== 'in_progress') {
            throw new BusinessRuleException('DEPARTURE_STATE', 'Seul un départ en cours peut être terminé.');
        }
        if ($passengers !== null) {
            if ($passengers < 0 || $passengers > 65535) {
                throw new BusinessRuleException('PASSENGERS_INVALID', 'Nombre de passagers invalide.');
            }
            $bus = Database::selectOne('SELECT seats FROM buses WHERE company_id = ? AND id = ?', [$this->tenant->id(), $dep['bus_id']]);
            if ($bus !== null && $passengers > (int) $bus['seats']) {
                throw new BusinessRuleException(
                    'CAPACITY_EXCEEDED',
                    sprintf('%d passagers dépassent la capacité du bus (%d places).', $passengers, (int) $bus['seats'])
                );
            }
        }
        $this->update($id, ['status' => 'completed', 'actual_arrival_at' => gmdate('Y-m-d H:i:s'), 'passengers_count' => $passengers]);
    }

    /**
     * Suppression logique : uniquement un départ planifié ou annulé (un départ affecté, en cours ou terminé
     * se désaffecte, s'annule ou reste dans l'historique).
     *
     * @throws BusinessRuleException DEPARTURE_STATE
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $dep = $this->findOrFail($id);
        if (!in_array($dep['status'], ['planned', 'cancelled'], true)) {
            throw new BusinessRuleException('DEPARTURE_STATE', 'Seul un départ planifié ou annulé peut être supprimé.');
        }
        return parent::delete($id, $deletedBy);
    }

    private function validDate(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return ($d !== false && $d->format('Y-m-d') === $value) ? $value : null;
    }
}
