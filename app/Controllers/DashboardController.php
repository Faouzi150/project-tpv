<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\View;
use App\Repositories\BusRepository;
use App\Repositories\StopRepository;

final class DashboardController
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $tenant = Tenant::current();

        $busRepo = new BusRepository();
        $stopRepo = new StopRepository();

        $busesCount = $busRepo->count();
        $stopsCount = $stopRepo->count();

        return Response::html(View::render('dashboard/index', [
            'title'      => 'Tableau de bord - ' . ($tenant?->name() ?? ''),
            'user'       => $user,
            'tenant'     => $tenant,
            'busesCount' => $busesCount,
            'stopsCount' => $stopsCount,
        ]));
    }
}
