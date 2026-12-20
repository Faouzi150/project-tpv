<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ParcHelpers;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\FleetAlertService;

/**
 * Alertes du parc : vidange tous les 5 000 km, assurances, contrôles techniques et permis (échéances à J-30).
 * Accès : stats.view_all, stats.view_fleet, ou le droit de voir la maintenance / la conformité (chaque section est
 * affichée selon les droits de l'utilisateur).
 */
final class AlertController
{
    use ParcHelpers;

    public const KIND_LABELS = [
        'oil_change' => 'Vidange', 'insurance' => 'Assurance', 'inspection' => 'Contrôle technique', 'license' => 'Permis de conduire',
    ];
    public const SEVERITY_LABELS = ['critical' => 'Critique', 'warning' => 'À surveiller', 'info' => 'Information'];

    public function index(Request $request): Response
    {
        $canMaintenance = $this->canAny(['maintenance.view', 'stats.view_fleet', 'stats.view_all']);
        $canCompliance  = $this->canAny(['compliance.view', 'stats.view_fleet', 'stats.view_all']);
        $this->requireAny(['maintenance.view', 'compliance.view', 'stats.view_fleet', 'stats.view_all']);

        $severity = $this->text($request->query('severity'));
        $keep = static fn (array $alerts): array => $severity === '' || !in_array($severity, ['critical', 'warning', 'info'], true)
            ? $alerts
            : array_values(array_filter($alerts, static fn (array $a): bool => $a['severity'] === $severity));

        $service = new FleetAlertService();
        $maintenance = $canMaintenance ? $service->maintenanceAlerts() : [];
        $compliance  = $canCompliance ? $service->complianceAlerts() : [];

        $counts = ['critical' => 0, 'warning' => 0, 'info' => 0, 'total' => 0];
        foreach (array_merge($maintenance, $compliance) as $a) {
            $counts[$a['severity']]++;
            $counts['total']++;
        }

        return Response::html(View::render('alerts/index', [
            'title'          => 'Alertes du parc',
            'user'           => Auth::user(),
            'maintenance'    => $keep($maintenance),
            'compliance'     => $keep($compliance),
            'counts'         => $counts,
            'severity'       => $severity,
            'canMaintenance' => $canMaintenance,
            'canCompliance'  => $canCompliance,
            'kindLabels'     => self::KIND_LABELS,
            'severityLabels' => self::SEVERITY_LABELS,
            'intervalKm'     => FleetAlertService::OIL_INTERVAL_KM,
            'warningDays'    => FleetAlertService::EXPIRY_WARNING_DAYS,
            'can'            => [
                'maintenance' => Auth::can('maintenance.create'),
                'insurance'   => Auth::can('compliance.create'),
                'driver'      => Auth::can('drivers.edit'),
            ],
        ]));
    }
}
