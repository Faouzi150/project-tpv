<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/**
 * Exige qu'un utilisateur soit authentifié.
 * Si l'utilisateur est anonyme, le redirige vers /login avec message flash.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        if (!Auth::check()) {
            if ($request->wantsJson()) {
                return Response::json(['error' => ['status' => 401, 'message' => 'Non authentifié.']], 401);
            }
            Session::flash('warning', 'Veuillez vous connecter pour accéder à cette page.');
            return Response::redirect('/login');
        }

        return $next($request);
    }
}
