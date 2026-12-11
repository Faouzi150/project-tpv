<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\ForbiddenException;

/**
 * Exige une permission spécifique pour accéder à la route.
 * Déclaration dans le routeur : [PermissionMiddleware::class . ':buses.view']
 */
final class PermissionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $permission)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return Response::redirect('/login');
        }

        if (!$user->can($this->permission)) {
            throw new ForbiddenException(sprintf('Permission requise manquante : %s.', $this->permission));
        }

        return $next($request);
    }
}
