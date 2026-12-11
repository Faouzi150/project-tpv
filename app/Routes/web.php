<?php

declare(strict_types=1);

use App\Controllers\DemoController;
use App\Controllers\HealthController;
use App\Core\Router;
use App\Middleware\CsrfMiddleware;

return static function (Router $router): void {
    $router->get('/', [HealthController::class, 'home']);
    $router->get('/health', [HealthController::class, 'status']);
    $router->get('/health/db', [HealthController::class, 'database']);

    // Démonstration du lot 2A (mode debug uniquement) : à supprimer au lot 2B
    $router->get('/demo', [DemoController::class, 'index']);
    $router->post('/demo', [DemoController::class, 'submit'], [CsrfMiddleware::class]);
};
