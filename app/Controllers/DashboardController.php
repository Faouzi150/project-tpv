<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ParcHelpers;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\View;
use App\Repositories\DepartureRepository;
use App\Repositories\FinanceRepository;
use App\Repositories\IncidentRepository;
use App\Repositories\MaintenanceRepository;
use App\Repositories\RouteRepository;
use App\Repositories\ServiceRepository;
use App\Repositories\StopRepository;
use App\Repositories\SubscriptionRepository;
use App\Services\FleetAlertService;
use DateTimeImmutable;

final class DashboardController
{
    use ParcHelpers;

    public function index(Request $request): Response
    {
        $user   = Auth::user();
        $tenant = Tenant::current();

        // chiffres d'exploitation : uniquement ceux que l'utilisateur a le droit de voir
        $ops = [];
        if (Auth::can('network.view')) {
            $ops['stops']  = (new StopRepository())->count();
            $ops['routes'] = (new RouteRepository())->count(['status' => 'active']);
        }
        if (Auth::can('services.view')) {
            $ops['services'] = (new ServiceRepository())->count(['is_active' => 1]);
        }
        if (Auth::can('departures.view')) {
            $deps  = new DepartureRepository();
            $today = $this->today();
            $ops['upcoming']   = $deps->search(['date_from' => $today, 'status' => 'planned'], 1, 1)['total']
                               + $deps->search(['date_from' => $today, 'status' => 'assigned'], 1, 1)['total'];
            $ops['unassigned'] = $deps->search(['date_from' => $today, 'status' => 'planned', 'unassigned' => 1], 1, 1)['total'];
        }

        // parc : alertes (vidange 5 000 km, assurances, contrôles, permis), maintenance et incidents
        $fleet = [];
        $service = null;
        $canMaintenance = $this->canAny(['maintenance.view', 'stats.view_fleet', 'stats.view_all']);
        $canCompliance  = $this->canAny(['compliance.view', 'stats.view_fleet', 'stats.view_all']);
        if ($canMaintenance || $canCompliance) {
            $service = new FleetAlertService();
        }
        if ($canMaintenance && $service !== null) {
            $fleet['maintenance'] = $this->bySeverity($service->maintenanceAlerts());
        }
        if ($canCompliance && $service !== null) {
            $fleet['compliance'] = $this->bySeverity($service->complianceAlerts());
        }
        if (Auth::can('maintenance.view')) {
            $m = new MaintenanceRepository();
            $fleet['maintenance_open'] = ['in_progress' => $m->search(['status' => 'in_progress'], 1, 1)['total'], 'planned' => $m->search(['status' => 'planned'], 1, 1)['total']];
        }
        if (Auth::can('incidents.view')) {
            $fleet['incidents'] = (new IncidentRepository())->openCounts();
        } elseif (Auth::can('incidents.view_own')) {
            $own = $this->ownDriverId();
            if ($own !== null) {
                $fleet['incidents_own'] = (new IncidentRepository())->search(['driver_id' => (string) $own, 'active' => '1'], 1, 1)['total'];
            }
        }

        // finances : aperçu du mois en cours (même source FinanceRepository que /finances),
        // uniquement pour les utilisateurs autorisés (finances.view, stats.view_all/finance)
        $finances = null;
        if ($this->canAny(['finances.view', 'stats.view_all', 'stats.view_finance'])) {
            $from     = (new DateTimeImmutable($this->today()))->modify('first day of this month')->format('Y-m-d');
            $finances = (new FinanceRepository())->overview($from, $this->today());
        }

        return Response::html(View::render('dashboard/index', [
            'title'    => 'Tableau de bord - ' . ($tenant?->name() ?? ''),
            'user'     => $user,
            'tenant'   => $tenant,
            'usage'    => (new SubscriptionRepository())->usage(),
            'ops'      => $ops,
            'fleet'    => $fleet,
            'finances' => $finances,
        ]));
    }

    /**
     * @param list<array<string, mixed>> $alerts
     * @return array{critical: int, warning: int, info: int, total: int}
     */
    private function bySeverity(array $alerts): array
    {
        $out = ['critical' => 0, 'warning' => 0, 'info' => 0, 'total' => 0];
        foreach ($alerts as $a) {
            $out[$a['severity']]++;
            $out['total']++;
        }
        return $out;
    }
}
