<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\Logger;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;

/** Protège toute requête qui modifie des données (POST, PUT, PATCH, DELETE). */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, callable $next): Response
    {
        if (in_array($request->method(), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        $this->assertSameOrigin($request);

        $token = $request->input('_csrf') ?? $request->header('x-csrf-token');
        if (!Csrf::verify($token)) {
            Logger::warning('Jeton CSRF refusé', ['path' => $request->path(), 'ip' => $request->ip()]);
            throw new HttpException(403, "Le formulaire n'est plus valide (session expirée ou jeton incorrect). Rechargez la page puis réessayez.");
        }
        return $next($request);
    }

    /** Défense en plus du jeton : si le navigateur indique l'origine, elle doit être ce site. */
    private function assertSameOrigin(Request $request): void
    {
        $origin = $request->header('origin');
        if ($origin === null) {
            return;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        $originHost = is_string($host) ? strtolower($host) . ($port !== null && $port !== false ? ':' . $port : '') : '';

        if ($originHost === '' || $originHost !== strtolower((string) $request->header('host'))) {
            Logger::warning('Origine refusée', ['origin' => $origin, 'path' => $request->path(), 'ip' => $request->ip()]);
            throw new HttpException(403, 'Origine non autorisée.');
        }
    }
}
