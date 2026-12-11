<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\HealthController;
use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\GuestMiddleware;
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
};
