<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\BusController;
use App\Controllers\DashboardController;
use App\Controllers\DepartureController;
use App\Controllers\DriverController;
use App\Controllers\UserAccountController;
use App\Controllers\HealthController;
use App\Controllers\RouteController;
use App\Controllers\ServiceController;
use App\Controllers\StopController;
use App\Controllers\AlertController;
use App\Controllers\DocumentController;
use App\Controllers\FinanceController;
use App\Controllers\FuelController;
use App\Controllers\IncidentController;
use App\Controllers\InspectionController;
use App\Controllers\InsuranceController;
use App\Controllers\MaintenanceController;
use App\Core\Router;
use App\Middleware\AnyPermissionMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\GuestMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Middleware\PlatformMiddleware;
use App\Middleware\RoleMiddleware;
use App\Middleware\TenantMiddleware;

return static function (Router $router): void {
    // Santé et monitoring
    $router->get('/', [HealthController::class, 'home']);
    $router->get('/health', [HealthController::class, 'status']);
    $router->get('/health/db', [HealthController::class, 'database']);

    // Authentification (Invités)
    $router->get('/login', [AuthController::class, 'showLogin'], [GuestMiddleware::class]);
    $router->post('/login', [AuthController::class, 'login'], [GuestMiddleware::class, CsrfMiddleware::class]);

    // Inscription publique de nouvelles entreprises (Lot 3)
    $router->get('/inscription', [AuthController::class, 'showRegister'], [GuestMiddleware::class]);
    $router->post('/inscription', [AuthController::class, 'register'], [GuestMiddleware::class, CsrfMiddleware::class]);

    // Déconnexion
    $router->post('/logout', [AuthController::class, 'logout'], [AuthMiddleware::class, CsrfMiddleware::class]);

    // Espace Entreprise (Tenant)
    $router->get('/dashboard', [DashboardController::class, 'index'], [AuthMiddleware::class, TenantMiddleware::class]);

    // Espace Plateforme (Super Admin) - Validation et gestion des entreprises
    $router->get('/admin/dashboard', [AdminController::class, 'dashboard'], [AuthMiddleware::class, PlatformMiddleware::class, PermissionMiddleware::class . ':platform.companies.view']);
    $router->post('/admin/companies/activate', [AdminController::class, 'activateCompany'], [AuthMiddleware::class, PlatformMiddleware::class, PermissionMiddleware::class . ':platform.companies.activate', CsrfMiddleware::class]);
    $router->post('/admin/companies/reject', [AdminController::class, 'rejectCompany'], [AuthMiddleware::class, PlatformMiddleware::class, PermissionMiddleware::class . ':platform.companies.suspend', CsrfMiddleware::class]);

    // Flotte (Lot 4) : bus et chauffeurs de l'entreprise courante.
    // Ordre des middlewares : authentification, contexte entreprise, CSRF, puis permission de la route.
    $router->group('', [AuthMiddleware::class, TenantMiddleware::class, CsrfMiddleware::class], static function (Router $r): void {
        $can = static fn (string $permission): array => [PermissionMiddleware::class . ':' . $permission];

        // Bus
        $r->get('/bus', [BusController::class, 'index'], $can('buses.view'));
        $r->get('/bus/nouveau', [BusController::class, 'create'], $can('buses.create'));
        $r->post('/bus', [BusController::class, 'store'], $can('buses.create'));
        $r->get('/bus/{id:int}/modifier', [BusController::class, 'edit'], $can('buses.edit'));
        $r->put('/bus/{id:int}', [BusController::class, 'update'], $can('buses.edit'));
        $r->delete('/bus/{id:int}', [BusController::class, 'destroy'], $can('buses.delete'));

        // Chauffeurs
        $r->get('/chauffeurs', [DriverController::class, 'index'], $can('drivers.view'));
        $r->get('/chauffeurs/nouveau', [DriverController::class, 'create'], $can('drivers.create'));
        $r->post('/chauffeurs', [DriverController::class, 'store'], $can('drivers.create'));
        $r->get('/chauffeurs/{id:int}/modifier', [DriverController::class, 'edit'], $can('drivers.edit'));
        $r->put('/chauffeurs/{id:int}', [DriverController::class, 'update'], $can('drivers.edit'));
        $r->delete('/chauffeurs/{id:int}', [DriverController::class, 'destroy'], $can('drivers.delete'));

        // Utilisateurs & Comptes (/utilisateurs, console admin unique : chauffeurs, comptables
        // et autres rôles d'entreprise ; administrateur d'entreprise uniquement, 403 sinon)
        $r->get('/utilisateurs', [UserAccountController::class, 'index'], [RoleMiddleware::class . ':company_admin']);
        $r->post('/utilisateurs', [UserAccountController::class, 'store'], [RoleMiddleware::class . ':company_admin']);
        $r->post('/utilisateurs/{userId:int}/mot-de-passe', [UserAccountController::class, 'resetPassword'], [RoleMiddleware::class . ':company_admin']);
        $r->post('/utilisateurs/{userId:int}/statut', [UserAccountController::class, 'toggleStatus'], [RoleMiddleware::class . ':company_admin']);
        // Ancienne page « Comptes chauffeurs » : redirige vers la console unifiée (compatibilité des anciens liens)
        $r->get('/chauffeurs/comptes', [UserAccountController::class, 'legacyDriversAccountsRedirect'], [RoleMiddleware::class . ':company_admin']);
    });

    // Exploitation (Lot 5) : réseau (arrêts, lignes), services et départs de l'entreprise courante.
    // Ordre des middlewares : authentification, contexte entreprise, CSRF, puis permission de la route.
    $router->group('', [AuthMiddleware::class, TenantMiddleware::class, CsrfMiddleware::class], static function (Router $r): void {
        $can = static fn (string $permission): array => [PermissionMiddleware::class . ':' . $permission];

        // Arrêts
        $r->get('/arrets', [StopController::class, 'index'], $can('network.view'));
        $r->get('/arrets/nouveau', [StopController::class, 'create'], $can('network.create'));
        $r->post('/arrets', [StopController::class, 'store'], $can('network.create'));
        $r->get('/arrets/{id:int}/modifier', [StopController::class, 'edit'], $can('network.edit'));
        $r->put('/arrets/{id:int}', [StopController::class, 'update'], $can('network.edit'));
        $r->delete('/arrets/{id:int}', [StopController::class, 'destroy'], $can('network.delete'));

        // Lignes et itinéraires
        $r->get('/lignes', [RouteController::class, 'index'], $can('network.view'));
        $r->get('/lignes/nouveau', [RouteController::class, 'create'], $can('network.create'));
        $r->post('/lignes', [RouteController::class, 'store'], $can('network.create'));
        $r->get('/lignes/{id:int}', [RouteController::class, 'show'], $can('network.view'));
        $r->get('/lignes/{id:int}/modifier', [RouteController::class, 'edit'], $can('network.edit'));
        $r->put('/lignes/{id:int}', [RouteController::class, 'update'], $can('network.edit'));
        $r->delete('/lignes/{id:int}', [RouteController::class, 'destroy'], $can('network.delete'));
        $r->get('/lignes/{id:int}/arrets', [RouteController::class, 'editStops'], $can('network.edit'));
        $r->put('/lignes/{id:int}/arrets', [RouteController::class, 'saveStops'], $can('network.edit'));

        // Services (horaires récurrents)
        $r->get('/services', [ServiceController::class, 'index'], $can('services.view'));
        $r->get('/services/nouveau', [ServiceController::class, 'create'], $can('services.create'));
        $r->post('/services', [ServiceController::class, 'store'], $can('services.create'));
        $r->get('/services/{id:int}', [ServiceController::class, 'show'], $can('services.view'));
        $r->get('/services/{id:int}/modifier', [ServiceController::class, 'edit'], $can('services.edit'));
        $r->put('/services/{id:int}', [ServiceController::class, 'update'], $can('services.edit'));
        $r->delete('/services/{id:int}', [ServiceController::class, 'destroy'], $can('services.delete'));
        $r->post('/services/{id:int}/generer', [ServiceController::class, 'generate'], $can('departures.create'));

        // Départs et affectations
        $r->get('/departs', [DepartureController::class, 'index'], $can('departures.view'));
        $r->get('/departs/nouveau', [DepartureController::class, 'create'], $can('departures.create'));
        $r->post('/departs', [DepartureController::class, 'store'], $can('departures.create'));
        $r->get('/departs/{id:int}', [DepartureController::class, 'show'], $can('departures.view'));
        $r->post('/departs/{id:int}/affecter', [DepartureController::class, 'assign'], $can('departures.assign'));
        $r->post('/departs/{id:int}/desaffecter', [DepartureController::class, 'unassign'], $can('departures.assign'));
        $r->post('/departs/{id:int}/replanifier', [DepartureController::class, 'reschedule'], $can('departures.edit'));
        $r->post('/departs/{id:int}/annuler', [DepartureController::class, 'cancel'], $can('departures.edit'));
        $r->post('/departs/{id:int}/demarrer', [DepartureController::class, 'start'], $can('departures.edit'));
        $r->post('/departs/{id:int}/terminer', [DepartureController::class, 'complete'], $can('departures.edit'));
        $r->delete('/departs/{id:int}', [DepartureController::class, 'destroy'], $can('departures.delete'));
    });

    // Parc et conformité (Lot 6) : assurances, contrôles techniques, maintenance, carburant, incidents, documents, alertes.
    // Ordre des middlewares : authentification, contexte entreprise, CSRF, puis permission(s) de la route.
    $router->group('', [AuthMiddleware::class, TenantMiddleware::class, CsrfMiddleware::class], static function (Router $r): void {
        $can = static fn (string $permission): array => [PermissionMiddleware::class . ':' . $permission];
        $any = static fn (string ...$permissions): array => [AnyPermissionMiddleware::class . ':' . implode(',', $permissions)];

        // Assurances
        $r->get('/assurances', [InsuranceController::class, 'index'], $can('compliance.view'));
        $r->get('/assurances/nouveau', [InsuranceController::class, 'create'], $can('compliance.create'));
        $r->post('/assurances', [InsuranceController::class, 'store'], $can('compliance.create'));
        $r->get('/assurances/{id:int}/modifier', [InsuranceController::class, 'edit'], $can('compliance.edit'));
        $r->put('/assurances/{id:int}', [InsuranceController::class, 'update'], $can('compliance.edit'));
        $r->delete('/assurances/{id:int}', [InsuranceController::class, 'destroy'], $can('compliance.delete'));

        // Contrôles techniques
        $r->get('/controles-techniques', [InspectionController::class, 'index'], $can('compliance.view'));
        $r->get('/controles-techniques/nouveau', [InspectionController::class, 'create'], $can('compliance.create'));
        $r->post('/controles-techniques', [InspectionController::class, 'store'], $can('compliance.create'));
        $r->get('/controles-techniques/{id:int}/modifier', [InspectionController::class, 'edit'], $can('compliance.edit'));
        $r->put('/controles-techniques/{id:int}', [InspectionController::class, 'update'], $can('compliance.edit'));
        $r->delete('/controles-techniques/{id:int}', [InspectionController::class, 'destroy'], $can('compliance.delete'));

        // Maintenance
        $r->get('/maintenances', [MaintenanceController::class, 'index'], $can('maintenance.view'));
        $r->get('/maintenances/nouveau', [MaintenanceController::class, 'create'], $can('maintenance.create'));
        $r->post('/maintenances', [MaintenanceController::class, 'store'], $can('maintenance.create'));
        $r->get('/maintenances/{id:int}', [MaintenanceController::class, 'show'], $can('maintenance.view'));
        $r->get('/maintenances/{id:int}/modifier', [MaintenanceController::class, 'edit'], $can('maintenance.edit'));
        $r->put('/maintenances/{id:int}', [MaintenanceController::class, 'update'], $can('maintenance.edit'));
        $r->post('/maintenances/{id:int}/demarrer', [MaintenanceController::class, 'start'], $can('maintenance.edit'));
        $r->post('/maintenances/{id:int}/terminer', [MaintenanceController::class, 'complete'], $can('maintenance.edit'));
        $r->post('/maintenances/{id:int}/annuler', [MaintenanceController::class, 'cancel'], $can('maintenance.edit'));
        $r->delete('/maintenances/{id:int}', [MaintenanceController::class, 'destroy'], $can('maintenance.delete'));

        // Carburant (fuel.create_own : un chauffeur saisit ses propres pleins)
        $r->get('/carburant', [FuelController::class, 'index'], $can('fuel.view'));
        $r->get('/carburant/nouveau', [FuelController::class, 'create'], $any('fuel.create', 'fuel.create_own'));
        $r->post('/carburant', [FuelController::class, 'store'], $any('fuel.create', 'fuel.create_own'));
        $r->get('/carburant/{id:int}/modifier', [FuelController::class, 'edit'], $can('fuel.edit'));
        $r->put('/carburant/{id:int}', [FuelController::class, 'update'], $can('fuel.edit'));
        $r->delete('/carburant/{id:int}', [FuelController::class, 'destroy'], $can('fuel.delete'));

        // Incidents (incidents.view_own / incidents.report : un chauffeur voit et déclare les siens)
        $r->get('/incidents', [IncidentController::class, 'index'], $any('incidents.view', 'incidents.view_own'));
        $r->get('/incidents/nouveau', [IncidentController::class, 'create'], $any('incidents.create', 'incidents.report'));
        $r->post('/incidents', [IncidentController::class, 'store'], $any('incidents.create', 'incidents.report'));
        $r->get('/incidents/{id:int}', [IncidentController::class, 'show'], $any('incidents.view', 'incidents.view_own'));
        $r->get('/incidents/{id:int}/modifier', [IncidentController::class, 'edit'], $can('incidents.edit'));
        $r->put('/incidents/{id:int}', [IncidentController::class, 'update'], $can('incidents.edit'));
        $r->post('/incidents/{id:int}/statut', [IncidentController::class, 'changeStatus'], $can('incidents.edit'));
        $r->delete('/incidents/{id:int}', [IncidentController::class, 'destroy'], $can('incidents.delete'));

        // Documents (téléchargement uniquement par le contrôleur, jamais par une URL directe)
        $r->get('/documents', [DocumentController::class, 'index'], $can('documents.view'));
        $r->get('/documents/nouveau', [DocumentController::class, 'create'], $can('documents.create'));
        $r->post('/documents', [DocumentController::class, 'store'], $can('documents.create'));
        $r->get('/documents/{id:int}', [DocumentController::class, 'show'], $can('documents.view'));
        $r->get('/documents/{id:int}/telecharger', [DocumentController::class, 'download'], $can('documents.view'));
        $r->get('/documents/{id:int}/voir', [DocumentController::class, 'view'], $can('documents.view'));
        $r->post('/documents/{id:int}/verifier', [DocumentController::class, 'verify'], $can('documents.view'));
        $r->delete('/documents/{id:int}', [DocumentController::class, 'destroy'], $can('documents.delete'));

        // Alertes du parc (vidange 5 000 km, assurances, contrôles techniques, permis)
        $r->get('/alertes', [AlertController::class, 'index'], $any('maintenance.view', 'compliance.view', 'stats.view_fleet', 'stats.view_all'));

        // Finances (Lot 7, Partie 2) : tableau de bord et KPIs en DZD, transactions manuelles,
        // catégories et exports CSV (même source FinanceRepository que les écrans).
        // Tableau de bord + exports : finances.view, stats.view_all ou stats.view_finance.
        $r->get('/finances', [FinanceController::class, 'dashboard'], $any('finances.view', 'stats.view_all', 'stats.view_finance'));
        $r->get('/finances/export-bus.csv', [FinanceController::class, 'exportBus'], $any('finances.view', 'stats.view_all', 'stats.view_finance'));
        $r->get('/finances/export-lignes.csv', [FinanceController::class, 'exportRoutes'], $any('finances.view', 'stats.view_all', 'stats.view_finance'));
        $r->get('/finances/transactions', [FinanceController::class, 'transactions'], $can('finances.view'));
        $r->get('/finances/transactions/nouvelle', [FinanceController::class, 'createTransaction'], $can('finances.create'));
        $r->post('/finances/transactions', [FinanceController::class, 'storeTransaction'], $can('finances.create'));
        $r->get('/finances/transactions/{id:int}/modifier', [FinanceController::class, 'editTransaction'], $can('finances.edit'));
        $r->put('/finances/transactions/{id:int}', [FinanceController::class, 'updateTransaction'], $can('finances.edit'));
        $r->delete('/finances/transactions/{id:int}', [FinanceController::class, 'destroyTransaction'], $can('finances.delete'));
        $r->get('/finances/categories', [FinanceController::class, 'categories'], $can('finances.view'));
        $r->post('/finances/categories', [FinanceController::class, 'storeCategory'], $can('finances.create'));
        $r->get('/finances/categories/{id:int}/modifier', [FinanceController::class, 'editCategory'], $can('finances.edit'));
        $r->put('/finances/categories/{id:int}', [FinanceController::class, 'updateCategory'], $can('finances.edit'));
        $r->delete('/finances/categories/{id:int}', [FinanceController::class, 'destroyCategory'], $can('finances.delete'));
    });
};
