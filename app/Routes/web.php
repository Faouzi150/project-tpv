<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\BusController;
use App\Controllers\DashboardController;
use App\Controllers\DepartureController;
use App\Controllers\DriverController;
use App\Controllers\HealthController;
use App\Controllers\RouteController;
use App\Controllers\ServiceController;
use App\Controllers\StopController;
use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\GuestMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Middleware\PlatformMiddleware;
use App\Middleware\RoleMiddleware;
use App\Middleware\TenantMiddleware;

return static function (Router $router): void {
    // Santé et monitoring
    $router->get('/', [HealthController::class, 'home']);
    $router->get('/health', [HealthController::class, 'status']);
    $router->get('/health/db', [HealthController::class, 'database']);

    // Authentification (Invités)
    $router->get('/login', [AuthController::class, 'showLogin'], [GuestMiddleware::class]);
    $router->post('/login', [AuthController::class, 'login'], [GuestMiddleware::class, CsrfMiddleware::class]);

    // Inscription publique de nouvelles entreprises (Lot 3)
    $router->get('/inscription', [AuthController::class, 'showRegister'], [GuestMiddleware::class]);
    $router->post('/inscription', [AuthController::class, 'register'], [GuestMiddleware::class, CsrfMiddleware::class]);

    // Déconnexion
    $router->post('/logout', [AuthController::class, 'logout'], [AuthMiddleware::class, CsrfMiddleware::class]);

    // Espace Entreprise (Tenant)
    $router->get('/dashboard', [DashboardController::class, 'index'], [AuthMiddleware::class, TenantMiddleware::class]);

    // Espace Plateforme (Super Admin) - Validation et gestion des entreprises
    $router->get('/admin/dashboard', [AdminController::class, 'dashboard'], [AuthMiddleware::class, PlatformMiddleware::class]);
    $router->post('/admin/companies/activate', [AdminController::class, 'activateCompany'], [AuthMiddleware::class, PlatformMiddleware::class, CsrfMiddleware::class]);
    $router->post('/admin/companies/reject', [AdminController::class, 'rejectCompany'], [AuthMiddleware::class, PlatformMiddleware::class, CsrfMiddleware::class]);

    // Flotte (Lot 4) : bus et chauffeurs de l'entreprise courante.
    // Ordre des middlewares : authentification, contexte entreprise, CSRF, puis permission de la route.
    $router->group('', [AuthMiddleware::class, TenantMiddleware::class, CsrfMiddleware::class], static function (Router $r): void {
        $can = static fn (string $permission): array => [PermissionMiddleware::class . ':' . $permission];

        // Bus
        $r->get('/bus', [BusController::class, 'index'], $can('buses.view'));
        $r->get('/bus/nouveau', [BusController::class, 'create'], $can('buses.create'));
        $r->post('/bus', [BusController::class, 'store'], $can('buses.create'));
        $r->get('/bus/{id:int}/modifier', [BusController::class, 'edit'], $can('buses.edit'));
        $r->put('/bus/{id:int}', [BusController::class, 'update'], $can('buses.edit'));
        $r->delete('/bus/{id:int}', [BusController::class, 'destroy'], $can('buses.delete'));

        // Chauffeurs
        $r->get('/chauffeurs', [DriverController::class, 'index'], $can('drivers.view'));
        $r->get('/chauffeurs/nouveau', [DriverController::class, 'create'], $can('drivers.create'));
        $r->post('/chauffeurs', [DriverController::class, 'store'], $can('drivers.create'));
        $r->get('/chauffeurs/{id:int}/modifier', [DriverController::class, 'edit'], $can('drivers.edit'));
        $r->put('/chauffeurs/{id:int}', [DriverController::class, 'update'], $can('drivers.edit'));
        $r->delete('/chauffeurs/{id:int}', [DriverController::class, 'destroy'], $can('drivers.delete'));
    });

    // Exploitation (Lot 5) : réseau (arrêts, lignes), services et départs de l'entreprise courante.
    // Ordre des middlewares : authentification, contexte entreprise, CSRF, puis permission de la route.
    $router->group('', [AuthMiddleware::class, TenantMiddleware::class, CsrfMiddleware::class], static function (Router $r): void {
        $can = static fn (string $permission): array => [PermissionMiddleware::class . ':' . $permission];

        // Arrêts
        $r->get('/arrets', [StopController::class, 'index'], $can('network.view'));
        $r->get('/arrets/nouveau', [StopController::class, 'create'], $can('network.create'));
        $r->post('/arrets', [StopController::class, 'store'], $can('network.create'));
        $r->get('/arrets/{id:int}/modifier', [StopController::class, 'edit'], $can('network.edit'));
        $r->put('/arrets/{id:int}', [StopController::class, 'update'], $can('network.edit'));
        $r->delete('/arrets/{id:int}', [StopController::class, 'destroy'], $can('network.delete'));

        // Lignes et itinéraires
        $r->get('/lignes', [RouteController::class, 'index'], $can('network.view'));
        $r->get('/lignes/nouveau', [RouteController::class, 'create'], $can('network.create'));
        $r->post('/lignes', [RouteController::class, 'store'], $can('network.create'));
        $r->get('/lignes/{id:int}', [RouteController::class, 'show'], $can('network.view'));
        $r->get('/lignes/{id:int}/modifier', [RouteController::class, 'edit'], $can('network.edit'));
        $r->put('/lignes/{id:int}', [RouteController::class, 'update'], $can('network.edit'));
        $r->delete('/lignes/{id:int}', [RouteController::class, 'destroy'], $can('network.delete'));
        $r->get('/lignes/{id:int}/arrets', [RouteController::class, 'editStops'], $can('network.edit'));
        $r->put('/lignes/{id:int}/arrets', [RouteController::class, 'saveStops'], $can('network.edit'));

        // Services (horaires récurrents)
        $r->get('/services', [ServiceController::class, 'index'], $can('services.view'));
        $r->get('/services/nouveau', [ServiceController::class, 'create'], $can('services.create'));
        $r->post('/services', [ServiceController::class, 'store'], $can('services.create'));
        $r->get('/services/{id:int}', [ServiceController::class, 'show'], $can('services.view'));
        $r->get('/services/{id:int}/modifier', [ServiceController::class, 'edit'], $can('services.edit'));
        $r->put('/services/{id:int}', [ServiceController::class, 'update'], $can('services.edit'));
        $r->delete('/services/{id:int}', [ServiceController::class, 'destroy'], $can('services.delete'));
        $r->post('/services/{id:int}/generer', [ServiceController::class, 'generate'], $can('departures.create'));

        // Départs et affectations
        $r->get('/departs', [DepartureController::class, 'index'], $can('departures.view'));
        $r->get('/departs/nouveau', [DepartureController::class, 'create'], $can('departures.create'));
        $r->post('/departs', [DepartureController::class, 'store'], $can('departures.create'));
        $r->get('/departs/{id:int}', [DepartureController::class, 'show'], $can('departures.view'));
        $r->post('/departs/{id:int}/affecter', [DepartureController::class, 'assign'], $can('departures.assign'));
        $r->post('/departs/{id:int}/desaffecter', [DepartureController::class, 'unassign'], $can('departures.assign'));
        $r->post('/departs/{id:int}/replanifier', [DepartureController::class, 'reschedule'], $can('departures.edit'));
        $r->post('/departs/{id:int}/annuler', [DepartureController::class, 'cancel'], $can('departures.edit'));
        $r->post('/departs/{id:int}/demarrer', [DepartureController::class, 'start'], $can('departures.edit'));
        $r->post('/departs/{id:int}/terminer', [DepartureController::class, 'complete'], $can('departures.edit'));
        $r->delete('/departs/{id:int}', [DepartureController::class, 'destroy'], $can('departures.delete'));
    });
};
