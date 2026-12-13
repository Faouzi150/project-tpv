<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ExploitationHelpers;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\View;
use App\Repositories\DepartureRepository;
use App\Repositories\RouteRepository;
use App\Repositories\ServiceRepository;
use App\Repositories\StopRepository;
use App\Repositories\SubscriptionRepository;

final class DashboardController
{
    use ExploitationHelpers;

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
            $deps = new DepartureRepository();
            $today = $this->today();
            $ops['upcoming']   = $deps->search(['date_from' => $today, 'status' => 'planned'], 1, 1)['total']
                               + $deps->search(['date_from' => $today, 'status' => 'assigned'], 1, 1)['total'];
            $ops['unassigned'] = $deps->search(['date_from' => $today, 'status' => 'planned', 'unassigned' => 1], 1, 1)['total'];
        }

        return Response::html(View::render('dashboard/index', [
            'title'  => 'Tableau de bord - ' . ($tenant?->name() ?? ''),
            'user'   => $user,
            'tenant' => $tenant,
            'usage'  => (new SubscriptionRepository())->usage(),
            'ops'    => $ops,
        ]));
    }
}
