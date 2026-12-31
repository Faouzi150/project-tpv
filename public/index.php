<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\ErrorController;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Logger;
use App\Core\Config;
use App\Core\RateLimit;
use App\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Core\SecurityHeaders;
use App\Core\Session;

$request = null;
try {
    $request = Request::fromGlobals();
    // TLS redirect belongs to the canonical production vhost (also covers static files).
    if (Config::get('app.env') === 'production' && !$request->isSecure()) {
        throw new HttpException(403, 'HTTPS requis.');
    }
    RateLimit::check($request);
    Session::init($request);
    Audit::init($request);
    Auth::boot();
    if ($request->suspicious() !== []) {
        Logger::warning('request.forbidden_fields');
    }
    $router = new Router();
    (require BASE_PATH . '/app/Routes/web.php')($router);
    $response = $router->dispatch($request);
} catch (Throwable $e) {
    $response = ErrorController::render($e, $request);
}

SecurityHeaders::apply($response, $request)->send();
