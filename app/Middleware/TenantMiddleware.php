<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\MiddlewareInterface;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Exceptions\ForbiddenException;

/**
 * Exige un contexte entreprise (Tenant) valide pour la requête.
 * Bloque les comptes non rattachés ou les entreprises suspendues/fermées.
 */
final class TenantMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return Response::redirect('/login');
        }

        if ($user->isPlatform()) {
            throw new ForbiddenException('Cette zone est réservée aux entreprises clientes.');
        }

        $tenant = Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Aucune entreprise valide associée à votre compte.');
        }

        if (!$tenant->isActive()) {
            throw new ForbiddenException(sprintf('L\'accès de votre entreprise est restreint (statut : %s).', $tenant->status()));
        }

        return $next($request);
    }
}
