<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\ForbiddenException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Alertes du parc de l'entreprise courante (lecture seule, calculées à la demande).
 *
 * Vidange : tous les 5 000 km à partir du kilométrage de la dernière maintenance PRÉVENTIVE terminée du bus
 * (MAX(mileage_km) des maintenances preventive + done). Kilométrage actuel = buses.mileage_km, mis à jour par les pleins
 * et les maintenances terminées.
 *   - overdue   : kilométrage actuel >= prochaine échéance ;
 *   - due_soon  : il reste 500 km ou moins ;
 *   - unknown   : aucune maintenance préventive terminée enregistrée et le compteur atteint déjà la zone d'alerte
 *                 (impossible de savoir quand a eu lieu la dernière vidange : saisir l'historique).
 * Expirations (J-30 par défaut) : assurance (plus lointaine échéance des polices non annulées), contrôle technique
 * (le plus récent ; « failed » = non conforme), permis des chauffeurs (hors « left »).
 *   - missing / failed / expired -> critique ; expiring (échéance dans 30 jours ou moins) -> avertissement.
 * Les bus vendus sont ignorés.
 */
final class FleetAlertService
{
    public const OIL_INTERVAL_KM    = 5000;
    public const OIL_WARNING_KM     = 500;
    public const EXPIRY_WARNING_DAYS = 30;

    private const RANK = ['critical' => 0, 'warning' => 1, 'info' => 2];

    private Tenant $tenant;
    private string $today;

    /**
     * @param string|null $today jour de référence AAAA-MM-JJ (défaut : aujourd'hui, fuseau de l'entreprise) — utile pour les tests
     */
    public function __construct(
        ?Tenant $tenant = null,
        ?string $today = null,
        private readonly int $oilIntervalKm = self::OIL_INTERVAL_KM,
        private readonly int $oilWarningKm = self::OIL_WARNING_KM,
        private readonly int $expiryWarningDays = self::EXPIRY_WARNING_DAYS,
    ) {
        $tenant ??= Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Contexte entreprise (Tenant) manquant.');
        }
        $this->tenant = $tenant;
        $this->today  = $today ?? (new DateTimeImmutable('now', new DateTimeZone($tenant->timezone())))->format('Y-m-d');
    }

    /**
     * Toutes les alertes, les plus graves d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->sort(array_merge($this->maintenanceAlerts(), $this->complianceAlerts()));
    }

    /**
     * Alertes d'un bus (vidange, assurance, contrôle technique).
     *
     * @return list<array<string, mixed>>
     */
    public function forBus(int $busId): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (array $a): bool => $a['subject_type'] === 'bus' && $a['subject_id'] === $busId
        ));
    }

    /**
     * @return array{critical: int, warning: int, info: int, total: int}
     */
    public function counts(): array
    {
        $counts = ['critical' => 0, 'warning' => 0, 'info' => 0, 'total' => 0];
        foreach ($this->all() as $a) {
            $counts[$a['severity']]++;
            $counts['total']++;
        }
        return $counts;
    }

    /**
     * Assurances, contrôles techniques et permis.
     *
     * @return list<array<string, mixed>>
     */
    public function complianceAlerts(): array
    {
        return $this->sort(array_merge($this->insuranceAlerts(), $this->inspectionAlerts(), $this->licenseAlerts()));
    }

    /**
     * Vidange tous les 5 000 km.
     *
     * @return list<array<string, mixed>>
     */
    public function maintenanceAlerts(): array
    {
        $company = $this->tenant->id();

        $baselines = [];
        foreach (Database::select(
            "SELECT bus_id, MAX(mileage_km) AS km FROM maintenance_records
              WHERE company_id = ? AND deleted_at IS NULL AND maintenance_type = 'preventive' AND status = 'done' AND mileage_km IS NOT NULL
              GROUP BY bus_id",
            [$company]
        ) as $r) {
            $baselines[(int) $r['bus_id']] = (int) $r['km'];
        }
        $scheduled = [];
        foreach (Database::select(
            "SELECT DISTINCT bus_id FROM maintenance_records
              WHERE company_id = ? AND deleted_at IS NULL AND maintenance_type = 'preventive' AND status IN ('planned', 'in_progress')",
            [$company]
        ) as $r) {
            $scheduled[(int) $r['bus_id']] = true;
        }

        $alerts = [];
        foreach ($this->buses() as $bus) {
            $busId   = (int) $bus['id'];
            $current = (int) $bus['mileage_km'];
            $last    = $baselines[$busId] ?? null;
            $note    = isset($scheduled[$busId]) ? ' Une maintenance préventive est déjà planifiée.' : '';

            if ($last === null) {
                if ($current < $this->oilIntervalKm - $this->oilWarningKm) {
                    continue;   // bus encore neuf : pas d'alerte
                }
                $alerts[] = $this->oilAlert($bus, 'unknown', 'info', null, null, null, sprintf(
                    'Aucune vidange enregistrée (compteur : %s km) : saisissez la dernière maintenance préventive pour activer le suivi.%s',
                    $this->km($current),
                    $note
                ));
                continue;
            }

            $next      = $last + $this->oilIntervalKm;
            $remaining = $next - $current;
            if ($remaining <= 0) {
                $alerts[] = $this->oilAlert($bus, 'overdue', 'critical', $last, $next, $remaining, sprintf(
                    'Vidange dépassée de %s km (dernière à %s km, prévue à %s km).%s',
                    $this->km(-$remaining),
                    $this->km($last),
                    $this->km($next),
                    $note
                ));
            } elseif ($remaining <= $this->oilWarningKm) {
                $alerts[] = $this->oilAlert($bus, 'due_soon', 'warning', $last, $next, $remaining, sprintf(
                    'Vidange à prévoir dans %s km (prévue à %s km).%s',
                    $this->km($remaining),
                    $this->km($next),
                    $note
                ));
            }
        }
        return $alerts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function insuranceAlerts(): array
    {
        $expiries = [];
        foreach (Database::select(
            "SELECT bus_id, MAX(expires_on) AS expires_on FROM insurance_policies
              WHERE company_id = ? AND deleted_at IS NULL AND status <> 'cancelled' GROUP BY bus_id",
            [$this->tenant->id()]
        ) as $r) {
            $expiries[(int) $r['bus_id']] = (string) $r['expires_on'];
        }

        $alerts = [];
        foreach ($this->buses() as $bus) {
            $due = $expiries[(int) $bus['id']] ?? null;
            $a   = $this->expiryAlert('insurance', 'bus', $bus, (string) $bus['plate_number'], $due, 'Assurance', 'Aucune assurance enregistrée');
            if ($a !== null) {
                $alerts[] = $a;
            }
        }
        return $alerts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function inspectionAlerts(): array
    {
        $latest = [];
        foreach (Database::select(
            'SELECT bus_id, result, next_due_on FROM (
                SELECT bus_id, result, next_due_on,
                       ROW_NUMBER() OVER (PARTITION BY bus_id ORDER BY inspected_on DESC, id DESC) AS rn
                  FROM technical_inspections WHERE company_id = ? AND deleted_at IS NULL
             ) x WHERE rn = 1',
            [$this->tenant->id()]
        ) as $r) {
            $latest[(int) $r['bus_id']] = $r;
        }

        $alerts = [];
        foreach ($this->buses() as $bus) {
            $row = $latest[(int) $bus['id']] ?? null;
            if ($row !== null && $row['result'] === 'failed') {
                $alerts[] = $this->alert('inspection', 'failed', 'critical', 'bus', (int) $bus['id'], (string) $bus['plate_number'], (string) $row['next_due_on'], null,
                    'Contrôle technique non conforme : le dernier contrôle est un échec, une nouvelle visite est à faire.');
                continue;
            }
            $a = $this->expiryAlert('inspection', 'bus', $bus, (string) $bus['plate_number'], $row !== null ? (string) $row['next_due_on'] : null, 'Contrôle technique', 'Aucun contrôle technique enregistré');
            if ($a !== null) {
                $alerts[] = $a;
            }
        }
        return $alerts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function licenseAlerts(): array
    {
        $alerts = [];
        foreach (Database::select(
            "SELECT id, first_name, last_name, license_expires_on FROM drivers
              WHERE company_id = ? AND deleted_at IS NULL AND status <> 'left' ORDER BY last_name, first_name",
            [$this->tenant->id()]
        ) as $d) {
            $label = trim((string) $d['last_name'] . ' ' . (string) $d['first_name']);
            $a = $this->expiryAlert('license', 'driver', $d, $label, (string) $d['license_expires_on'], 'Permis de conduire', 'Aucun permis enregistré');
            if ($a !== null) {
                $alerts[] = $a;
            }
        }
        return $alerts;
    }

    // ------------------------------------------------------------------ outils

    /**
     * @return list<array<string, mixed>> bus non vendus, par plaque
     */
    private function buses(): array
    {
        return Database::select(
            "SELECT id, plate_number, mileage_km, status FROM buses
              WHERE company_id = ? AND deleted_at IS NULL AND status <> 'sold' ORDER BY plate_number",
            [$this->tenant->id()]
        );
    }

    /**
     * Alerte d'échéance (assurance, contrôle, permis) ou null si tout va bien.
     *
     * @param array<string, mixed> $subject
     * @return array<string, mixed>|null
     */
    private function expiryAlert(string $kind, string $subjectType, array $subject, string $label, ?string $dueOn, string $name, string $missingMessage): ?array
    {
        $id = (int) $subject['id'];
        if ($dueOn === null) {
            return $this->alert($kind, 'missing', 'critical', $subjectType, $id, $label, null, null, $missingMessage . '.');
        }

        $days = $this->daysUntil($dueOn);
        if ($days < 0) {
            return $this->alert($kind, 'expired', 'critical', $subjectType, $id, $label, $dueOn, $days,
                sprintf('%s expiré(e) depuis %d jour(s) (échéance : %s).', $name, -$days, $this->fr($dueOn)));
        }
        if ($days <= $this->expiryWarningDays) {
            return $this->alert($kind, 'expiring', 'warning', $subjectType, $id, $label, $dueOn, $days,
                $days === 0
                    ? sprintf('%s : échéance aujourd\'hui (%s).', $name, $this->fr($dueOn))
                    : sprintf('%s : échéance dans %d jour(s) (%s).', $name, $days, $this->fr($dueOn)));
        }
        return null;
    }

    /**
     * @param array<string, mixed> $bus
     * @return array<string, mixed>
     */
    private function oilAlert(array $bus, string $level, string $severity, ?int $lastKm, ?int $nextKm, ?int $remaining, string $message): array
    {
        return $this->alert('oil_change', $level, $severity, 'bus', (int) $bus['id'], (string) $bus['plate_number'], null, null, $message) + [
            'current_km'      => (int) $bus['mileage_km'],
            'last_service_km' => $lastKm,
            'next_due_km'     => $nextKm,
            'remaining_km'    => $remaining,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function alert(string $kind, string $level, string $severity, string $subjectType, int $subjectId, string $label, ?string $dueOn, ?int $daysLeft, string $message): array
    {
        return [
            'kind'         => $kind,
            'level'        => $level,
            'severity'     => $severity,
            'subject_type' => $subjectType,
            'subject_id'   => $subjectId,
            'label'        => $label,
            'due_on'       => $dueOn,
            'days_left'    => $daysLeft,
            'message'      => $message,
        ];
    }

    /** Nombre de jours entre aujourd'hui et $date (négatif si passé). */
    private function daysUntil(string $date): int
    {
        $diff = (new DateTimeImmutable($this->today))->diff(new DateTimeImmutable($date));
        return $diff->invert === 1 ? -(int) $diff->days : (int) $diff->days;
    }

    private function fr(string $date): string
    {
        return (new DateTimeImmutable($date))->format('d/m/Y');
    }

    private function km(int $value): string
    {
        return number_format($value, 0, ',', ' ');
    }

    /**
     * @param list<array<string, mixed>> $alerts
     * @return list<array<string, mixed>>
     */
    private function sort(array $alerts): array
    {
        usort($alerts, static fn (array $a, array $b): int =>
            self::RANK[$a['severity']] <=> self::RANK[$b['severity']]
            ?: strcmp((string) $a['kind'], (string) $b['kind'])
            ?: strcmp((string) $a['label'], (string) $b['label']));
        return $alerts;
    }
}
