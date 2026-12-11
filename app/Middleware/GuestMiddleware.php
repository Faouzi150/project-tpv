<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;

/**
 * Empêche un utilisateur déjà connecté d'accéder aux pages réservées aux invités (ex: /login).
 */
final class GuestMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        if (Auth::check()) {
            $user = Auth::user();
            $target = $user !== null && $user->isPlatform() ? '/admin/dashboard' : '/dashboard';
            return Response::redirect($target);
        }

        return $next($request);
    }
}
