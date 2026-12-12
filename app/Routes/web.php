<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\BusController;
use App\Controllers\DashboardController;
use App\Controllers\DriverController;
use App\Controllers\HealthController;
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
};
