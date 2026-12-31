<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 4 - Etape 2 : CRUD de la flotte (bus et chauffeurs) à travers le routeur
 * (authentification, contexte entreprise, CSRF, permissions, validation, quotas, isolation, audit).
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot4_crud.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Core\Tenant;
use App\Repositories\BusRepository;
use App\Repositories\DriverRepository;

echo "=== Tests Lot 4 - Etape 2 (CRUD flotte via le routeur) ===\n\n";

$testsPassed = 0;
$testsFailed = 0;

function assertTest(bool $condition, string $description, string $detail = ''): void
{
    global $testsPassed, $testsFailed;
    if ($condition) {
        echo "  [OK] " . $description . "\n";
        $testsPassed++;
    } else {
        echo "  [ÉCHEC] " . $description . ($detail !== '' ? "  -> {$detail}" : '') . "\n";
        $testsFailed++;
    }
}

function makeCompany(string $planCode, string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot4 CRUD {$label} {$uniq}";

    $companyId = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L4CRUD-{$uniq}", "l4crud_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );

    $plan = Database::selectOne('SELECT id FROM plans WHERE code = ?', [$planCode]);
    if ($plan === null) {
        throw new RuntimeException("Formule introuvable : {$planCode} (exécutez seed_plans.sql).");
    }
    Database::execute(
        "INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at)
         VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)",
        [$companyId, (int) $plan['id']]
    );

    return new Tenant($companyId, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function makeUser(int $companyId, int $roleId, string $label): int
{
    $uniq   = (string) random_int(100000, 999999);
    $userId = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status)
         VALUES (?, 'company', ?, ?, ?, ?, 'active')",
        [$companyId, "l4crud_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), 'Test', ucfirst($label)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$userId, $roleId]);
    return $userId;
}

/** Connecte (ou déconnecte si null) l'utilisateur dans la session mémoire du mode CLI. */
function loginAs(?int $userId): void
{
    Auth::logout();
    if ($userId !== null) {
        Session::set('credential_stamp', hash('sha256', Database::selectOne('SELECT password_hash FROM users WHERE id = ?', [$userId])['password_hash']));
        Session::set('user_id', $userId);
        Auth::boot();
    }
}

/**
 * Envoie une requête au routeur. PUT / DELETE passent par POST + _method, comme dans un navigateur.
 * @return array{status: int|null, error: string|null, message: string}
 */
function send(Router $router, string $verb, string $path, array $fields = [], bool $withCsrf = true, array $query = []): array
{
    $method = $verb;
    if (in_array($verb, ['PUT', 'PATCH', 'DELETE'], true)) {
        $method = 'POST';
        $fields['_method'] = $verb;
    }
    if ($method === 'POST' && $withCsrf) {
        $fields['_csrf'] = Csrf::token();
    }

    $request = new Request($method, $path, $query, $method === 'GET' ? [] : $fields);
    try {
        return ['status' => $router->dispatch($request)->status(), 'error' => null, 'message' => ''];
    } catch (Throwable $e) {
        return ['status' => null, 'error' => (new ReflectionClass($e))->getShortName(), 'message' => $e->getMessage()];
    }
}

function d(array $r): string
{
    return $r['error'] !== null ? "{$r['error']}: {$r['message']}" : 'HTTP ' . $r['status'];
}

function busFields(string $plate, array $extra = []): array
{
    return array_merge([
        'plate_number' => $plate, 'fleet_number' => 'F-' . $plate, 'brand' => 'Mercedes', 'model' => 'Travego',
        'manufacture_year' => '2022', 'seats' => '50', 'fuel_type' => 'diesel', 'mileage_km' => '1000', 'status' => 'active',
    ], $extra);
}

function driverFields(string $license, array $extra = []): array
{
    return array_merge([
        'first_name' => 'Karim', 'last_name' => 'Benali', 'phone' => '', 'license_number' => $license,
        'license_category' => 'D', 'license_expires_on' => '2031-05-01', 'hired_on' => '', 'status' => 'active',
    ], $extra);
}

/** Ligne prête pour l'insertion directe en base (valeurs vides = NULL, contrairement à un formulaire). */
function driverRow(string $license): array
{
    return [
        'first_name' => 'Chauffeur', 'last_name' => 'Test', 'phone' => null, 'license_number' => $license,
        'license_category' => 'D', 'license_expires_on' => '2031-05-01', 'hired_on' => null, 'status' => 'active',
    ];
}

try {
    $router = new Router();
    (require dirname(__DIR__) . '/app/Routes/web.php')($router);

    $tA = makeCompany('essentiel', 'A');   // 5 bus, 10 chauffeurs
    $tB = makeCompany('pro', 'B');         // autre entreprise (isolation)

    $adminRole = Database::selectOne("SELECT id FROM roles WHERE code = 'company_admin' AND scope = 'company'");
    if ($adminRole === null) {
        throw new RuntimeException("Rôle company_admin introuvable (exécutez seed_reference.sql).");
    }
    $adminA = makeUser($tA->id(), (int) $adminRole['id'], 'admin');

    $busesA   = new BusRepository($tA);
    $driversA = new DriverRepository($tA);

    // ------------------------------------------------------------------ 1. Accès
    echo "[1/7] Accès et protection des routes...\n";
    loginAs(null);
    $r = send($router, 'GET', '/bus');
    assertTest($r['status'] === 302, "Visiteur anonyme : GET /bus redirige vers /login", d($r));
    $r = send($router, 'POST', '/bus', busFields('T4-ANON'));
    assertTest($r['status'] === 302, "Visiteur anonyme : POST /bus redirigé (aucune création)", d($r));

    loginAs($adminA);
    foreach (['/dashboard', '/bus', '/bus/nouveau', '/chauffeurs', '/chauffeurs/nouveau'] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "Admin entreprise : GET {$path} -> 200", d($r));
    }
    $r = send($router, 'GET', '/bus', [], true, ['q' => 'T4', 'status' => 'active', 'page' => 'abc']);
    assertTest($r['status'] === 200, "GET /bus avec filtres et page invalide -> 200", d($r));
    $r = send($router, 'GET', '/bus', [], true, ['q' => ['x'], 'status' => ['y']]);
    assertTest($r['status'] === 200, "GET /bus avec paramètres tableau -> 200 (aucune erreur)", d($r));

    $r = send($router, 'POST', '/bus', busFields('T4-NOCSRF'), false);
    assertTest($r['error'] === 'HttpException' && $busesA->findByPlate('T4-NOCSRF') === null, "POST sans jeton CSRF refusé, aucun bus créé", d($r));

    // ------------------------------------------------------------------ 2. Bus : CRUD
    echo "\n[2/7] Bus : ajout, validation, modification, suppression...\n";
    $r = send($router, 'POST', '/bus', busFields('T4-001'));
    $bus1 = $busesA->findByPlate('T4-001');
    assertTest($r['status'] === 302 && $bus1 !== null, "Création du bus T4-001", d($r));
    assertTest($bus1 !== null && (int) $bus1['company_id'] === $tA->id(), "Le bus appartient à l'entreprise connectée");
    $id1 = (int) ($bus1['id'] ?? 0);

    $a = Database::selectOne("SELECT id FROM audit_logs WHERE action = 'bus.created' AND entity_id = ?", [$id1]);
    assertTest($a !== null, "Audit bus.created enregistré");

    $r = send($router, 'POST', '/bus', busFields('T4-BAD', ['seats' => '0', 'fuel_type' => 'rocket']));
    assertTest($r['status'] === 422 && $busesA->findByPlate('T4-BAD') === null, "Données invalides : 422 et rien d'inséré", d($r));

    $r = send($router, 'POST', '/bus', busFields('T4-001'));
    assertTest($r['status'] === 422 && $busesA->count() === 1, "Plaque en double refusée (422)", d($r));

    $r = send($router, 'GET', "/bus/{$id1}/modifier");
    assertTest($r['status'] === 200, "GET /bus/{id}/modifier -> 200", d($r));

    $r = send($router, 'PUT', "/bus/{$id1}", busFields('T4-001', ['brand' => 'Volvo', 'status' => 'maintenance']));
    $row = $busesA->find($id1);
    assertTest($r['status'] === 302 && $row !== null && $row['brand'] === 'Volvo' && $row['status'] === 'maintenance', "Modification via PUT (_method) : marque et statut changés", d($r));
    $a = Database::selectOne("SELECT id FROM audit_logs WHERE action = 'bus.updated' AND entity_id = ?", [$id1]);
    assertTest($a !== null, "Audit bus.updated enregistré");

    $r = send($router, 'PUT', "/bus/{$id1}", busFields('T4-001', ['seats' => 'abc']));
    assertTest($r['status'] === 422, "Modification invalide : 422", d($r));

    send($router, 'POST', '/bus', busFields('T4-002'));
    $id2   = (int) ($busesA->findByPlate('T4-002')['id'] ?? 0);
    $r = send($router, 'PUT', "/bus/{$id2}", busFields('T4-001'));
    assertTest($r['status'] === 422, "Modifier T4-002 avec la plaque de T4-001 : refusé (422)", d($r));
    $r = send($router, 'PUT', "/bus/{$id2}", busFields('T4-002', ['brand' => 'Isuzu']));
    assertTest($r['status'] === 302, "Modifier un bus en gardant sa propre plaque : accepté", d($r));

    $r = send($router, 'DELETE', "/bus/{$id2}");
    assertTest($r['status'] === 302 && $busesA->find($id2) !== null, "Suppression sans confirmation : le bus reste", d($r));
    $r = send($router, 'DELETE', "/bus/{$id2}", ['confirm' => '1']);
    $del = Database::selectOne('SELECT deleted_at FROM buses WHERE id = ?', [$id2]);
    assertTest($r['status'] === 302 && !empty($del['deleted_at']) && $busesA->find($id2) === null, "Suppression confirmée : deleted_at renseigné, bus invisible", d($r));
    $a = Database::selectOne("SELECT id FROM audit_logs WHERE action = 'bus.deleted' AND entity_id = ?", [$id2]);
    assertTest($a !== null, "Audit bus.deleted enregistré");

    // ------------------------------------------------------------------ 3. Bus : quota
    echo "\n[3/7] Bus : plafond de la formule essentiel (5)...\n";
    foreach (['T4-003', 'T4-004', 'T4-005', 'T4-006'] as $plate) {
        send($router, 'POST', '/bus', busFields($plate));
    }
    assertTest($busesA->count() === 5, "5 bus créés via l'interface (plafond atteint)", 'count=' . $busesA->count());
    $r = send($router, 'POST', '/bus', busFields('T4-007'));
    assertTest($r['status'] === 302 && $busesA->count() === 5 && $busesA->findByPlate('T4-007') === null, "6e bus refusé : redirection avec message, rien d'inséré", d($r));
    $r = send($router, 'GET', '/bus/nouveau');
    assertTest($r['status'] === 302, "Le formulaire d'ajout redirige quand le plafond est atteint", d($r));
    $r = send($router, 'DELETE', '/bus/' . (int) $busesA->findByPlate('T4-006')['id'], ['confirm' => '1']);
    $r = send($router, 'POST', '/bus', busFields('T4-006'));
    assertTest($busesA->count() === 5 && $busesA->findByPlate('T4-006') !== null, "Après suppression, la place est libérée et la plaque réutilisable", d($r));

    // ------------------------------------------------------------------ 4. Chauffeurs
    echo "\n[4/7] Chauffeurs : ajout, validation, modification, suppression...\n";
    $r = send($router, 'POST', '/chauffeurs', driverFields('D4-001'));
    $drv1 = $driversA->findByLicense('D4-001');
    assertTest($r['status'] === 302 && $drv1 !== null && (int) $drv1['company_id'] === $tA->id(), "Création du chauffeur D4-001", d($r));
    $did1 = (int) ($drv1['id'] ?? 0);
    $a = Database::selectOne("SELECT id FROM audit_logs WHERE action = 'driver.created' AND entity_id = ?", [$did1]);
    assertTest($a !== null, "Audit driver.created enregistré");

    $r = send($router, 'POST', '/chauffeurs', driverFields('D4-BAD', ['license_expires_on' => '2031-13-45']));
    assertTest($r['status'] === 422 && $driversA->findByLicense('D4-BAD') === null, "Date de permis invalide : 422", d($r));
    $r = send($router, 'POST', '/chauffeurs', driverFields('D4-001'));
    assertTest($r['status'] === 422 && $driversA->count() === 1, "Permis en double refusé (422)", d($r));

    $r = send($router, 'GET', "/chauffeurs/{$did1}/modifier");
    assertTest($r['status'] === 200, "GET /chauffeurs/{id}/modifier -> 200", d($r));
    $r = send($router, 'PUT', "/chauffeurs/{$did1}", driverFields('D4-001', ['phone' => '0555123456', 'status' => 'on_leave']));
    $row = $driversA->find($did1);
    assertTest($r['status'] === 302 && $row !== null && $row['phone'] === '0555123456' && $row['status'] === 'on_leave', "Modification via PUT : téléphone et statut changés", d($r));

    $r = send($router, 'DELETE', "/chauffeurs/{$did1}", ['confirm' => '1']);
    $del = Database::selectOne('SELECT deleted_at FROM drivers WHERE id = ?', [$did1]);
    assertTest($r['status'] === 302 && !empty($del['deleted_at']) && $driversA->count() === 0, "Suppression confirmée du chauffeur (soft-delete)", d($r));

    // ------------------------------------------------------------------ 5. Chauffeurs : quota
    echo "\n[5/7] Chauffeurs : plafond de la formule essentiel (10)...\n";
    for ($i = 1; $i <= 10; $i++) {
        $driversA->create(driverRow("D4-1{$i}"));
    }
    assertTest($driversA->count() === 10, "10 chauffeurs en place (plafond atteint)");
    $r = send($router, 'POST', '/chauffeurs', driverFields('D4-999'));
    assertTest($r['status'] === 302 && $driversA->count() === 10 && $driversA->findByLicense('D4-999') === null, "11e chauffeur refusé via l'interface", d($r));
    $r = send($router, 'GET', '/chauffeurs/nouveau');
    assertTest($r['status'] === 302, "Le formulaire d'ajout de chauffeur redirige au plafond", d($r));

    // ------------------------------------------------------------------ 6. Isolation
    echo "\n[6/7] Isolation entre entreprises...\n";
    $busB = (new BusRepository($tB))->create(busFields('T4-B-001'));
    $drvB = (new DriverRepository($tB))->create(driverRow('D4-B-001'));

    loginAs($adminA);
    foreach ([
        ['GET', "/bus/{$busB}/modifier"], ['PUT', "/bus/{$busB}"], ['DELETE', "/bus/{$busB}"],
        ['GET', "/chauffeurs/{$drvB}/modifier"], ['PUT', "/chauffeurs/{$drvB}"], ['DELETE', "/chauffeurs/{$drvB}"],
    ] as [$verb, $path]) {
        $fields = str_starts_with($path, '/bus') ? busFields('T4-HACK', ['confirm' => '1']) : driverFields('D4-HACK', ['confirm' => '1']);
        $r = send($router, $verb, $path, $fields);
        assertTest($r['error'] === 'NotFoundException', "{$verb} {$path} (ressource d'une autre entreprise) -> 404", d($r));
    }
    $still = Database::selectOne('SELECT brand, deleted_at FROM buses WHERE id = ?', [$busB]);
    assertTest($still['brand'] === 'Mercedes' && $still['deleted_at'] === null, "Le bus de l'autre entreprise est intact");
    $r = send($router, 'GET', '/bus/999999999/modifier');
    assertTest($r['error'] === 'NotFoundException', "Bus inexistant -> 404", d($r));

    // ------------------------------------------------------------------ 7. Permissions
    echo "\n[7/7] Permissions et types de comptes...\n";
    $viewerRole = Database::selectOne(
        "SELECT r.id FROM roles r
         WHERE r.scope = 'company' AND r.code <> 'company_admin'
           AND EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                       WHERE rp.role_id = r.id AND p.code = 'buses.view')
           AND NOT EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                           WHERE rp.role_id = r.id AND p.code IN ('buses.create', 'buses.edit', 'buses.delete'))
         LIMIT 1"
    );
    if ($viewerRole === null) {
        echo "  [IGNORÉ] Aucun rôle entreprise en lecture seule sur les bus : tests de permission sautés\n";
    } else {
        $viewer = makeUser($tA->id(), (int) $viewerRole['id'], 'viewer');
        loginAs($viewer);
        $r = send($router, 'GET', '/bus');
        assertTest($r['status'] === 200, "Rôle lecture seule : GET /bus autorisé", d($r));
        $r = send($router, 'GET', '/bus/nouveau');
        assertTest($r['error'] === 'ForbiddenException', "Rôle lecture seule : GET /bus/nouveau interdit (403)", d($r));
        $before = $busesA->count();
        $r = send($router, 'POST', '/bus', busFields('T4-VIEWER'));
        assertTest($r['error'] === 'ForbiddenException' && $busesA->count() === $before, "Rôle lecture seule : POST /bus interdit, rien créé", d($r));
        $r = send($router, 'DELETE', '/bus/' . (int) $busesA->findByPlate('T4-001')['id'], ['confirm' => '1']);
        assertTest($r['error'] === 'ForbiddenException' && $busesA->findByPlate('T4-001') !== null, "Rôle lecture seule : DELETE interdit, bus intact", d($r));
    }

    $platform = Database::selectOne("SELECT id FROM users WHERE user_type = 'platform' AND status = 'active' AND deleted_at IS NULL LIMIT 1");
    if ($platform === null) {
        echo "  [IGNORÉ] Aucun super admin : test du compte plateforme sauté (exécutez seed_super_admin.php)\n";
    } else {
        loginAs((int) $platform['id']);
        $r = send($router, 'GET', '/bus');
        assertTest($r['error'] === 'ForbiddenException', "Compte plateforme : GET /bus interdit (zone réservée aux entreprises)", d($r));
    }

    loginAs(null);
} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

echo "\n=======================================================\n";
echo "Résultat Lot 4 - Etape 2 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> CRUD flotte (bus et chauffeurs) 100% VALIDÉ !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
