<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\ForbiddenException;

/**
 * Exige que l'utilisateur soit un agent de la plateforme (user_type = 'platform').
 */
final class PlatformMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return Response::redirect('/login');
        }

        if (!$user->isPlatform()) {
            throw new ForbiddenException('Zone réservée aux administrateurs de la plateforme.');
        }

        return $next($request);
    }
}
