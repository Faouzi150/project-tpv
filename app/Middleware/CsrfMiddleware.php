<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\Config;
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
            Logger::warning('csrf.rejected');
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
        $expected = Config::get('app.env') === 'production'
            ? rtrim((string) Config::get('app.url'), '/')
            : ($request->isSecure() ? 'https://' : 'http://') . $request->header('host');
        if (strcasecmp($origin, $expected) !== 0) {
            Logger::warning('csrf.origin_rejected');
            throw new HttpException(403, 'Origine non autorisée.');
        }
    }
}
