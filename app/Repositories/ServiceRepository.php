<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;
use DateTimeImmutable;

/**
 * Services = horaires récurrents d'une ligne (heure locale de l'entreprise, jours ISO 1 = lundi … 7 = dimanche,
 * période de validité). La table service_days n'a ni id ni suppression logique : jours remplacés en bloc.
 * La ligne d'un service ne peut plus changer (les départs générés référencent le couple service + ligne).
 */
final class ServiceRepository extends TenantRepository
{
    use Paginates;

    protected function table(): string
    {
        return 'services';
    }

    /**
     * @return list<int> jours ISO triés
     */
    public function days(int $serviceId): array
    {
        $rows = Database::select(
            'SELECT weekday FROM service_days WHERE company_id = ? AND service_id = ? ORDER BY weekday',
            [$this->tenant->id(), $serviceId]
        );
        return array_map(static fn (array $r): int => (int) $r['weekday'], $rows);
    }

    /**
     * @return array<string, mixed> le service avec la clé 'days'
     */
    public function findWithDays(int $id): array
    {
        $service = $this->findOrFail($id);
        $service['days'] = $this->days($id);
        return $service;
    }

    /**
     * Liste paginée. $filters : 'q' (nom), 'route_id', 'is_active' (0/1).
     * Chaque service porte route_code, route_name et 'weekdays' (ex. « 1,3,5 »).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['s.company_id = ?', 's.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $routeId = (int) ($filters['route_id'] ?? 0);
        if ($routeId > 0) {
            $where[]  = 's.route_id = ?';
            $params[] = $routeId;
        }
        if (isset($filters['is_active']) && in_array((string) $filters['is_active'], ['0', '1'], true)) {
            $where[]  = 's.is_active = ?';
            $params[] = (int) $filters['is_active'];
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]  = 's.name LIKE ?';
            $params[] = $this->likeTerm($q);
        }

        return $this->paginate(
            's.*, r.code AS route_code, r.name AS route_name,
             (SELECT GROUP_CONCAT(sd.weekday ORDER BY sd.weekday) FROM service_days sd
               WHERE sd.company_id = s.company_id AND sd.service_id = s.id) AS weekdays',
            'FROM services s JOIN routes r ON r.company_id = s.company_id AND r.id = s.route_id',
            implode(' AND ', $where),
            $params,
            's.name ASC, s.departure_time ASC',
            $page,
            $perPage
        );
    }

    /**
     * Crée un service et ses jours de circulation.
     *
     * @param array<string, mixed> $data route_id, name, departure_time (HH:MM), valid_from, valid_to (optionnel), is_active (optionnel)
     * @param list<int|string>     $weekdays
     * @throws \App\Exceptions\NotFoundException ligne d'une autre entreprise ou supprimée
     * @throws BusinessRuleException SERVICE_INVALID
     */
    public function create(array $data, array $weekdays): int
    {
        (new RouteRepository($this->tenant))->findOrFail((int) ($data['route_id'] ?? 0));
        $clean = $this->normalize($data);
        $days  = $this->normalizeDays($weekdays);

        $id = 0;
        Database::transaction(function () use (&$id, $clean, $days): void {
            $id = $this->insert($clean);
            $this->writeDays($id, $days);
        });
        return $id;
    }

    /**
     * Modifie un service (et ses jours si $weekdays est fourni).
     *
     * @param array<string, mixed> $data
     * @param list<int|string>|null $weekdays
     * @throws BusinessRuleException SERVICE_INVALID, SERVICE_ROUTE_LOCKED
     */
    public function updateService(int $id, array $data, ?array $weekdays = null): void
    {
        $service = $this->findOrFail($id);

        if (isset($data['route_id']) && (int) $data['route_id'] !== (int) $service['route_id']) {
            throw new BusinessRuleException('SERVICE_ROUTE_LOCKED', 'La ligne d\'un service ne peut pas être modifiée : créez un nouveau service.');
        }
        unset($data['route_id']);

        $clean = $this->normalize(array_merge($service, $data), false);
        $days  = $weekdays !== null ? $this->normalizeDays($weekdays) : null;

        Database::transaction(function () use ($id, $clean, $days): void {
            $this->update($id, $clean);
            if ($days !== null) {
                $this->writeDays($id, $days);
            }
        });
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, bool $withRoute = true): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('SERVICE_INVALID', $message);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw $fail('Le nom du service est obligatoire (120 caractères maximum).');
        }

        $time = trim((string) ($data['departure_time'] ?? ''));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time) !== 1) {
            throw $fail('L\'heure de départ est invalide (format HH:MM).');
        }
        if (strlen($time) === 5) {
            $time .= ':00';
        }

        $from = $this->date($data['valid_from'] ?? null);
        if ($from === null) {
            throw $fail('La date de début de validité est obligatoire (AAAA-MM-JJ).');
        }
        $toRaw = $data['valid_to'] ?? null;
        $to    = ($toRaw === null || $toRaw === '') ? null : $this->date($toRaw);
        if (($toRaw !== null && $toRaw !== '') && $to === null) {
            throw $fail('La date de fin de validité est invalide (AAAA-MM-JJ).');
        }
        if ($to !== null && $to < $from) {
            throw $fail('La fin de validité ne peut pas précéder le début.');
        }

        $clean = [
            'name'           => $name,
            'departure_time' => $time,
            'valid_from'     => $from,
            'valid_to'       => $to,
            'is_active'      => !empty($data['is_active']) ? 1 : (array_key_exists('is_active', $data) ? 0 : 1),
        ];
        if ($withRoute) {
            $clean['route_id'] = (int) $data['route_id'];
        }
        return $clean;
    }

    /**
     * @param list<int|string> $weekdays
     * @return list<int>
     */
    private function normalizeDays(array $weekdays): array
    {
        $days = [];
        foreach ($weekdays as $d) {
            if (!is_numeric($d) || (int) $d < 1 || (int) $d > 7) {
                throw new BusinessRuleException('SERVICE_INVALID', 'Les jours de circulation doivent être compris entre 1 (lundi) et 7 (dimanche).');
            }
            $days[(int) $d] = (int) $d;
        }
        if ($days === []) {
            throw new BusinessRuleException('SERVICE_INVALID', 'Choisissez au moins un jour de circulation.');
        }
        ksort($days);
        return array_values($days);
    }

    /** @param list<int> $days */
    private function writeDays(int $serviceId, array $days): void
    {
        $company = $this->tenant->id();
        Database::execute('DELETE FROM service_days WHERE company_id = ? AND service_id = ?', [$company, $serviceId]);
        foreach ($days as $day) {
            Database::execute(
                'INSERT INTO service_days (company_id, service_id, weekday) VALUES (?, ?, ?)',
                [$company, $serviceId, $day]
            );
        }
    }

    private function date(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return ($d !== false && $d->format('Y-m-d') === $value) ? $value : null;
    }
}
