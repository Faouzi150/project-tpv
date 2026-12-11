<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\ForbiddenException;

/**
 * Exige un rôle spécifique de la plateforme ou de l'entreprise (ex: 'super_admin' ou 'company_admin').
 * Déclaration dans le routeur : [RoleMiddleware::class . ':super_admin']
 */
final class RoleMiddleware implements MiddlewareInterface
{
    private array $roles;

    public function __construct(string ...$roles)
    {
        $this->roles = $roles;
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return Response::redirect('/login');
        }

        if (!in_array($user->roleCode(), $this->roles, true)) {
            throw new ForbiddenException('Rôle non autorisé pour cette action.');
        }

        return $next($request);
    }
}
