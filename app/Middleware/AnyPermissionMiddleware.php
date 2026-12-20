<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\ForbiddenException;

/**
 * Exige AU MOINS UNE des permissions listées.
 * Déclaration : AnyPermissionMiddleware::class . ':fuel.create,fuel.create_own'
 */
final class AnyPermissionMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $permissions;

    public function __construct(string ...$permissions)
    {
        $this->permissions = array_values($permissions);
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return Response::redirect('/login');
        }

        foreach ($this->permissions as $permission) {
            if ($user->can($permission)) {
                return $next($request);
            }
        }
        throw new ForbiddenException('Permission requise manquante : ' . implode(' ou ', $this->permissions) . '.');
    }
}
