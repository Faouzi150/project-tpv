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
use App\Middleware\TenantMiddleware;

return static function (Router $router): void {
    $router->get('/', [HealthController::class, 'home']);
    $router->get('/health', [HealthController::class, 'status']);
    $router->get('/health/db', [HealthController::class, 'database']);

    $router->get('/login', [AuthController::class, 'showLogin'], [GuestMiddleware::class]);
    $router->post('/login', [AuthController::class, 'login'], [GuestMiddleware::class, CsrfMiddleware::class]);

    $router->post('/logout', [AuthController::class, 'logout'], [AuthMiddleware::class, CsrfMiddleware::class]);

    $router->get('/dashboard', [DashboardController::class, 'index'], [AuthMiddleware::class, TenantMiddleware::class]);

    $router->get('/admin/dashboard', [AdminController::class, 'dashboard'], [AuthMiddleware::class, PlatformMiddleware::class]);
};
