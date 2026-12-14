<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;
use App\Repositories\Concerns\TenantClock;

/**
 * Incidents (incidents) : panne, accident, retard, passager, circulation, autre.
 *
 * Règles : au moins un lien (départ, bus ou chauffeur) ; un départ renseigné fournit son bus par défaut ;
 * cycle de vie open -> in_progress -> resolved -> closed (une résolution est obligatoire pour « resolved ») ;
 * un incident clos n'est plus modifiable. Les droits « *_own » (chauffeur) se vérifient dans le contrôleur : voir
 * driverIdOfUser(), et les filtres reported_by / driver_id de search().
 */
final class IncidentRepository extends TenantRepository
{
    use Paginates;
    use TenantClock;

    public const TYPES      = ['breakdown', 'accident', 'delay', 'passenger', 'traffic', 'other'];
    public const SEVERITIES = ['minor', 'major', 'critical'];
    public const STATUSES   = ['open', 'in_progress', 'resolved', 'closed'];

    /** statut actuel => statuts suivants autorisés */
    private const TRANSITIONS = [
        'open'        => ['in_progress', 'resolved'],
        'in_progress' => ['resolved'],
        'resolved'    => ['closed', 'in_progress'],
        'closed'      => [],
    ];

    protected function table(): string
    {
        return 'incidents';
    }

    /**
     * Liste paginée, le plus récent d'abord.
     * $filters : status, severity, type, bus_id, driver_id, reported_by, active (1 = ouverts ou en cours), date_from / date_to (jours locaux).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['i.company_id = ?', 'i.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        foreach (['status' => self::STATUSES, 'severity' => self::SEVERITIES, 'type' => self::TYPES] as $key => $allowed) {
            $v = (string) ($filters[$key] ?? '');
            if (in_array($v, $allowed, true)) {
                $where[]  = "i.{$key} = ?";
                $params[] = $v;
            }
        }
        foreach (['bus_id', 'driver_id', 'reported_by'] as $key) {
            $v = (int) ($filters[$key] ?? 0);
            if ($v > 0) {
                $where[]  = "i.{$key} = ?";
                $params[] = $v;
            }
        }
        if (!empty($filters['active'])) {
            $where[] = "i.status IN ('open', 'in_progress')";
        }
        $from = $this->dateOrNull($filters['date_from'] ?? null);
        if ($from !== null) {
            $where[]  = 'i.occurred_at >= ?';
            $params[] = $this->utcDayRange($from)[0];
        }
        $to = $this->dateOrNull($filters['date_to'] ?? null);
        if ($to !== null) {
            $where[]  = 'i.occurred_at < ?';
            $params[] = $this->utcDayRange($to)[1];
        }

        return $this->paginate(
            "i.*, b.plate_number, CONCAT(d.last_name, ' ', d.first_name) AS driver_name",
            'FROM incidents i
               LEFT JOIN buses b ON b.company_id = i.company_id AND b.id = i.bus_id
               LEFT JOIN drivers d ON d.company_id = i.company_id AND d.id = i.driver_id',
            implode(' AND ', $where),
            $params,
            'i.occurred_at DESC, i.id DESC',
            $page,
            $perPage
        );
    }

    /**
     * Nombre d'incidents ouverts ou en cours par gravité.
     *
     * @return array{minor: int, major: int, critical: int, total: int}
     */
    public function openCounts(): array
    {
        $out = ['minor' => 0, 'major' => 0, 'critical' => 0, 'total' => 0];
        foreach (Database::select(
            "SELECT severity, COUNT(*) AS n FROM incidents
              WHERE company_id = ? AND deleted_at IS NULL AND status IN ('open', 'in_progress') GROUP BY severity",
            [$this->tenant->id()]
        ) as $row) {
            $out[(string) $row['severity']] = (int) $row['n'];
            $out['total'] += (int) $row['n'];
        }
        return $out;
    }

    /** Chauffeur lié au compte utilisateur (drivers.user_id), pour les droits « *_own ». */
    public function driverIdOfUser(int $userId): ?int
    {
        $row = Database::selectOne(
            'SELECT id FROM drivers WHERE company_id = ? AND user_id = ? AND deleted_at IS NULL LIMIT 1',
            [$this->tenant->id(), $userId]
        );
        return $row !== null ? (int) $row['id'] : null;
    }

    /**
     * Déclare un incident (statut « open »).
     *
     * @param array<string, mixed> $data type, severity, occurred_at (UTC), description, departure_id / bus_id / driver_id (au moins un)
     * @param int                  $reportedBy utilisateur qui déclare (users.id de l'entreprise)
     * @throws BusinessRuleException INCIDENT_INVALID, INCIDENT_LINK_REQUIRED
     * @throws \App\Exceptions\NotFoundException départ, bus ou chauffeur d'une autre entreprise
     */
    public function report(array $data, int $reportedBy): int
    {
        $clean = $this->normalize($data);

        $departureId = (int) ($data['departure_id'] ?? 0);
        $busId       = (int) ($data['bus_id'] ?? 0);
        $driverId    = (int) ($data['driver_id'] ?? 0);
        if ($departureId <= 0 && $busId <= 0 && $driverId <= 0) {
            throw new BusinessRuleException('INCIDENT_LINK_REQUIRED', 'Rattachez l\'incident à un départ, à un bus ou à un chauffeur.');
        }

        if ($departureId > 0) {
            $departure = (new DepartureRepository($this->tenant))->findOrFail($departureId);
            if ($busId <= 0 && $departure['bus_id'] !== null) {
                $busId = (int) $departure['bus_id'];
            }
        }
        if ($busId > 0) {
            (new BusRepository($this->tenant))->findOrFail($busId);
        }
        if ($driverId > 0) {
            (new DriverRepository($this->tenant))->findOrFail($driverId);
        }

        return $this->insert($clean + [
            'departure_id' => $departureId > 0 ? $departureId : null,
            'bus_id'       => $busId > 0 ? $busId : null,
            'driver_id'    => $driverId > 0 ? $driverId : null,
            'reported_by'  => $reportedBy,
            'status'       => 'open',
        ]);
    }

    /**
     * Modifie la description, le type, la gravité ou la date (pas les liens, ni le statut). Refusé sur un incident clos.
     *
     * @param array<string, mixed> $data
     * @throws BusinessRuleException INCIDENT_LOCKED, INCIDENT_INVALID
     */
    public function update(int $id, array $data): int
    {
        $old = $this->findOrFail($id);
        if ($old['status'] === 'closed') {
            throw new BusinessRuleException('INCIDENT_LOCKED', 'Un incident clos n\'est plus modifiable.');
        }

        $clean = $this->normalize(array_merge($old, array_intersect_key($data, array_flip(['type', 'severity', 'occurred_at', 'description']))));
        return parent::update($id, $clean);
    }

    /**
     * Change le statut selon le cycle open -> in_progress -> resolved -> closed.
     * « resolved » exige une résolution (texte) et horodate resolved_at ; revenir à « in_progress » efface resolved_at.
     *
     * @throws BusinessRuleException INCIDENT_TRANSITION, INCIDENT_RESOLUTION_REQUIRED
     */
    public function changeStatus(int $id, string $status, ?string $resolution = null): void
    {
        $old = $this->findOrFail($id);
        if (!in_array($status, self::STATUSES, true) || !in_array($status, self::TRANSITIONS[$old['status']], true)) {
            throw new BusinessRuleException('INCIDENT_TRANSITION', 'Ce changement de statut n\'est pas possible depuis le statut actuel de l\'incident.');
        }

        $data = ['status' => $status];
        if ($status === 'resolved') {
            $resolution = trim((string) $resolution);
            if ($resolution === '' || mb_strlen($resolution) > 5000) {
                throw new BusinessRuleException('INCIDENT_RESOLUTION_REQUIRED', 'Décrivez la résolution de l\'incident (5000 caractères maximum).');
            }
            $data['resolution']  = $resolution;
            $data['resolved_at'] = $this->nowUtc();
        } elseif ($status === 'in_progress') {
            $data['resolved_at'] = null;
        }
        parent::update($id, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('INCIDENT_INVALID', $message);

        $type = (string) ($data['type'] ?? 'other');
        $severity = (string) ($data['severity'] ?? 'minor');
        if (!in_array($type, self::TYPES, true) || !in_array($severity, self::SEVERITIES, true)) {
            throw $fail('Type ou gravité d\'incident invalide.');
        }
        $occurred = $this->utcOrNull($data['occurred_at'] ?? null);
        if ($occurred === null) {
            throw $fail('La date de l\'incident est obligatoire (UTC, AAAA-MM-JJ HH:MM:SS).');
        }
        if ($occurred > gmdate('Y-m-d H:i:s', time() + 3600)) {
            throw $fail('La date de l\'incident ne peut pas être dans le futur.');
        }
        $description = trim((string) ($data['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 5000) {
            throw $fail('La description est obligatoire (5000 caractères maximum).');
        }

        return ['type' => $type, 'severity' => $severity, 'occurred_at' => $occurred, 'description' => $description];
    }
}
