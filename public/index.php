<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\ErrorController;
use App\Core\Audit;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Router;
use App\Core\SecurityHeaders;
use App\Core\Session;

try {
    $request = Request::fromGlobals();
} catch (Throwable $e) {
    // Requête illisible (chemin invalide, JSON trop volumineux...) : réponse d'erreur directe.
    SecurityHeaders::apply(ErrorController::render($e, null), null)->send();
    return;
}

Session::init($request);
Audit::init($request);

// Une clé interdite (company_id...) dans la requête est ignorée, mais signalée.
foreach ($request->suspicious() as $key) {
    Logger::warning('Clé interdite ignorée', ['key' => $key, 'path' => $request->path(), 'ip' => $request->ip()]);
}

$router = new Router();
(require BASE_PATH . '/app/Routes/web.php')($router);

try {
    $response = $router->dispatch($request);
} catch (Throwable $e) {
    $response = ErrorController::render($e, $request);
}

SecurityHeaders::apply($response, $request)->send();
