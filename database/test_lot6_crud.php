<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 6 - Etape 2 : écrans du parc (assurances, contrôles techniques, maintenance, carburant, incidents,
 * documents, alertes) à travers le routeur : accès, CSRF, permissions (dont les droits « _own » du chauffeur),
 * validation, règles métier (blocage d'affectation d'un bus en maintenance, conformité du bus, vidange 5 000 km),
 * envoi sécurisé de documents, suppression logique et isolation entre entreprises (404).
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_crud.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\DocumentController;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Core\Tenant;
use App\Repositories\BusRepository;
use App\Repositories\DepartureRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\DriverRepository;
use App\Repositories\FuelLogRepository;
use App\Repositories\IncidentRepository;
use App\Repositories\InsurancePolicyRepository;
use App\Repositories\MaintenanceRepository;
use App\Repositories\RouteRepository;
use App\Repositories\StopRepository;
use App\Repositories\TechnicalInspectionRepository;
use App\Services\DepartureService;

echo "=== Tests Lot 6 - Etape 2 (écrans du parc via le routeur) ===\n\n";

$testsPassed  = 0;
$testsFailed  = 0;
$htmlReadable = true;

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

function assertHtml(array $r, string $needle, string $description): void
{
    global $htmlReadable;
    if (!$htmlReadable) {
        echo "  [IGNORÉ] {$description} (HTML illisible en CLI)\n";
        return;
    }
    assertTest(str_contains($r['html'], $needle), $description, "« {$needle} » absent de la page");
}

function assertFlash(string $needle, string $description): void
{
    $messages = array_map(static fn (array $f): string => (string) $f['message'], Session::consumeFlash());
    $found = false;
    foreach ($messages as $m) {
        $found = $found || str_contains($m, $needle);
    }
    assertTest($found, $description, 'messages : ' . json_encode($messages, JSON_UNESCAPED_UNICODE));
}

function makeCompany(string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot6 CRUD {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L6CRUD-{$uniq}", "l6crud_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    $p = Database::selectOne("SELECT id FROM plans WHERE code = 'pro'");
    if ($p === null) {
        throw new RuntimeException('Formule « pro » introuvable (exécutez seed_plans.sql).');
    }
    Database::execute("INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at) VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)", [$id, (int) $p['id']]);
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function makeUser(int $companyId, int $roleId, string $label): int
{
    $uniq = (string) random_int(100000, 999999);
    $uid  = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (?, 'company', ?, ?, 'Test', ?, 'active')",
        [$companyId, "l6crud_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), ucfirst($label)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$uid, $roleId]);
    return $uid;
}

/** Rôle entreprise (hors company_admin) qui possède TOUTES les permissions $has et AUCUNE des permissions $lacks. */
function findRole(array $has, array $lacks): ?int
{
    $sql = "SELECT r.id FROM roles r WHERE r.scope = 'company' AND r.code <> 'company_admin'";
    foreach ($has as $_) {
        $sql .= ' AND EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = r.id AND p.code = ?)';
    }
    $sql .= ' AND NOT EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = r.id AND p.code IN ('
          . implode(',', array_fill(0, count($lacks), '?')) . ')) LIMIT 1';
    $row = Database::selectOne($sql, array_merge($has, $lacks));
    return $row !== null ? (int) $row['id'] : null;
}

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
 * @return array{status: int|null, error: string|null, message: string, html: string}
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
    Session::consumeFlash();

    $request = new Request($method, $path, $query, $method === 'GET' ? [] : $fields);
    try {
        $response = $router->dispatch($request);
        $html = '';
        try {
            ob_start();
            $response->send();
            $html = (string) ob_get_clean();
        } catch (Throwable) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }
        return ['status' => $response->status(), 'error' => null, 'message' => '', 'html' => $html];
    } catch (Throwable $e) {
        return ['status' => null, 'error' => (new ReflectionClass($e))->getShortName(), 'message' => $e->getMessage(), 'html' => ''];
    }
}

/** Envoi multipart : renseigne $_FILES comme PHP le ferait. */
function sendUpload(Router $router, string $path, array $fields, ?array $file): array
{
    unset($_FILES['file']);
    if ($file !== null) {
        $_FILES['file'] = $file;
    }
    $r = send($router, 'POST', $path, $fields);
    unset($_FILES['file']);
    return $r;
}

function d(array $r): string
{
    return $r['error'] !== null ? "{$r['error']}: {$r['message']}" : 'HTTP ' . $r['status'];
}

function row(string $table, int $id): array
{
    return Database::selectOne("SELECT * FROM {$table} WHERE id = ?", [$id]) ?? [];
}

function audit(string $action, int $entityId): bool
{
    return Database::selectOne('SELECT id FROM audit_logs WHERE action = ? AND entity_id = ? LIMIT 1', [$action, $entityId]) !== null;
}

function addBus(Tenant $t, string $plate, int $mileage = 0): int
{
    return (new BusRepository($t))->insert(['plate_number' => $plate, 'brand' => 'Mercedes', 'model' => 'Travego', 'seats' => 50, 'fuel_type' => 'diesel', 'mileage_km' => $mileage, 'status' => 'active']);
}

function addDriver(Tenant $t, string $license, ?int $userId = null, string $expires = '2040-01-01'): int
{
    return (new DriverRepository($t))->insert([
        'first_name' => 'Chauffeur', 'last_name' => $license, 'license_number' => $license,
        'license_expires_on' => $expires, 'status' => 'active', 'user_id' => $userId,
    ]);
}

function addDocs(Tenant $t, int $busId, string $today): void
{
    $d = static fn (int $n): string => (new DateTimeImmutable($today))->modify(sprintf('%+d days', $n))->format('Y-m-d');
    (new InsurancePolicyRepository($t))->create(['bus_id' => $busId, 'insurer' => 'CAAT', 'policy_number' => 'T-' . $busId, 'starts_on' => $d(-30), 'expires_on' => $d(400)]);
    (new TechnicalInspectionRepository($t))->create(['bus_id' => $busId, 'inspected_on' => $d(-30), 'next_due_on' => $d(400), 'result' => 'passed']);
}

function network(Tenant $t): int
{
    $stops  = new StopRepository($t);
    $routes = new RouteRepository($t);
    $s1 = $stops->insert(['name' => 'Gare A', 'city' => 'Sétif']);
    $s2 = $stops->insert(['name' => 'Gare B', 'city' => 'Alger']);
    $id = $routes->create(['code' => 'LN', 'name' => 'Test', 'distance_km' => 300, 'duration_min' => 240]);
    $routes->replaceStops($id, [
        ['stop_id' => $s1, 'offset_minutes' => 0, 'distance_from_start_km' => 0],
        ['stop_id' => $s2, 'offset_minutes' => 240, 'distance_from_start_km' => 300],
    ]);
    $routes->update($id, ['status' => 'active']);
    return $id;
}

$storedFiles = [];

try {
    $router = new Router();
    (require dirname(__DIR__) . '/app/Routes/web.php')($router);

    $tA = makeCompany('A');
    $tB = makeCompany('B');
    $tz    = new DateTimeZone('Africa/Algiers');
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $day   = static fn (int $n): string => (new DateTimeImmutable($today))->modify(sprintf('%+d days', $n))->format('Y-m-d');

    $adminRole = Database::selectOne("SELECT id FROM roles WHERE code = 'company_admin' AND scope = 'company'");
    if ($adminRole === null) {
        throw new RuntimeException('Rôle company_admin introuvable (exécutez seed_reference.sql).');
    }
    $adminA = makeUser($tA->id(), (int) $adminRole['id'], 'admin');

    $driverRole = findRole(['fuel.create_own', 'incidents.report', 'incidents.view_own'], ['fuel.create', 'incidents.create', 'incidents.view', 'documents.view']);
    $readRole   = findRole(['compliance.view', 'maintenance.view', 'documents.view'], [
        'compliance.create', 'compliance.edit', 'compliance.delete', 'maintenance.create', 'maintenance.edit', 'maintenance.delete',
        'documents.create', 'documents.delete', 'fuel.create', 'fuel.edit', 'fuel.delete', 'incidents.create', 'incidents.edit', 'incidents.delete',
    ]);

    $insA = new InsurancePolicyRepository($tA);
    $ctA  = new TechnicalInspectionRepository($tA);
    $mtA  = new MaintenanceRepository($tA);
    $fuA  = new FuelLogRepository($tA);
    $inA  = new IncidentRepository($tA);
    $dcA  = new DocumentRepository($tA);

    // ------------------------------------------------------------------ 1. Accès
    echo "[1/10] Accès et protection des nouvelles routes...\n";
    loginAs(null);
    foreach (['/assurances', '/controles-techniques', '/maintenances', '/carburant', '/incidents', '/documents', '/alertes'] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 302, "Visiteur anonyme : GET {$path} redirigé vers /login", d($r));
    }
    loginAs($adminA);
    foreach (['/dashboard', '/alertes', '/assurances', '/assurances/nouveau', '/controles-techniques', '/controles-techniques/nouveau', '/maintenances', '/maintenances/nouveau',
              '/carburant', '/carburant/nouveau', '/incidents', '/incidents/nouveau', '/documents', '/documents/nouveau'] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "Admin entreprise : GET {$path} -> 200", d($r));
        if ($path === '/dashboard' && ($r['html'] === '' || !str_contains($r['html'], 'Tableau de bord'))) {
            $htmlReadable = false;
        }
    }
    $r = send($router, 'POST', '/assurances', ['insurer' => 'X'], false);
    assertTest($r['error'] === 'HttpException', "POST sans jeton CSRF refusé", d($r));

    // ------------------------------------------------------------------ 2. Assurances et contrôles techniques
    echo "\n[2/10] Assurances et contrôles techniques...\n";
    $b1 = addBus($tA, 'L6C-001', 12000);
    $pol = ['bus_id' => (string) $b1, 'insurer' => 'CAAT', 'policy_number' => 'POL-C1', 'starts_on' => $day(-30), 'expires_on' => $day(335), 'premium_amount' => '85000'];
    $r = send($router, 'POST', '/assurances', $pol);
    $p1 = (int) ($insA->findByPolicyNumber('POL-C1')['id'] ?? 0);
    assertTest($r['status'] === 302 && $p1 > 0 && (int) row('insurance_policies', $p1)['bus_id'] === $b1, "Police créée", d($r));
    assertTest(audit('insurance.created', $p1), "Audit insurance.created enregistré");
    $r = send($router, 'POST', '/assurances', $pol);
    assertTest($r['status'] === 422, "N° de police en double : 422", d($r));
    assertHtml($r, 'déjà enregistré', "Message de doublon en français");
    $r = send($router, 'POST', '/assurances', array_merge($pol, ['policy_number' => 'POL-C2', 'expires_on' => $day(-30)]));
    assertTest($r['status'] === 422, "Échéance avant le début : 422", d($r));
    assertHtml($r, 'postérieure', "Message : échéance postérieure au début");
    $r = send($router, 'POST', '/assurances', array_merge($pol, ['policy_number' => 'POL-C3', 'insurer' => '']));
    assertTest($r['status'] === 422, "Assureur vide : 422", d($r));
    $r = send($router, 'GET', "/assurances/{$p1}/modifier");
    assertTest($r['status'] === 200, "GET /assurances/{id}/modifier -> 200", d($r));
    $r = send($router, 'PUT', "/assurances/{$p1}", ['insurer' => 'SAA', 'policy_number' => 'POL-C1', 'starts_on' => $day(-30), 'expires_on' => $day(335), 'premium_amount' => '90000', 'status' => 'active']);
    assertTest($r['status'] === 302 && row('insurance_policies', $p1)['insurer'] === 'SAA', "Modification de la police (PUT)", d($r));
    $r = send($router, 'GET', '/assurances', [], true, ['expires_before' => $day(400), 'q' => ['x']]);
    assertTest($r['status'] === 200, "Liste filtrée avec paramètre tableau : aucune erreur", d($r));
    $r = send($router, 'DELETE', "/assurances/{$p1}");
    assertTest($r['status'] === 302 && $insA->find($p1) !== null, "Suppression sans confirmation : la police reste", d($r));
    assertFlash('confirmation', "Message flash : case de confirmation à cocher");

    $ctp = ['bus_id' => (string) $b1, 'inspected_on' => $day(-30), 'next_due_on' => $day(335), 'result' => 'passed', 'center' => 'CTA Sétif', 'cost' => '4500'];
    $r = send($router, 'POST', '/controles-techniques', $ctp);
    $c1 = (int) ($ctA->latestForBus($b1)['id'] ?? 0);
    assertTest($r['status'] === 302 && $c1 > 0, "Contrôle technique créé", d($r));
    $r = send($router, 'POST', '/controles-techniques', array_merge($ctp, ['next_due_on' => $day(-30)]));
    assertTest($r['status'] === 422, "Échéance non postérieure au contrôle : 422", d($r));
    assertHtml($r, 'postérieure', "Message : échéance postérieure");
    $r = send($router, 'PUT', "/controles-techniques/{$c1}", array_merge($ctp, ['result' => 'failed']));
    assertTest($r['status'] === 302 && row('technical_inspections', $c1)['result'] === 'failed', "Modification du résultat du contrôle", d($r));
    send($router, 'PUT', "/controles-techniques/{$c1}", $ctp);

    // ------------------------------------------------------------------ 3. Maintenance
    echo "\n[3/10] Maintenance : cycle de vie et règles...\n";
    $b2 = addBus($tA, 'L6C-M02', 12000);
    $d20 = $day(20);
    $mForm = ['bus_id' => (string) $b2, 'maintenance_type' => 'preventive', 'status' => 'planned', 'starts_at' => "{$d20}T09:00", 'ends_at' => "{$d20}T12:00",
              'blocks_bus' => '1', 'description' => 'Vidange', 'supplier' => 'Garage Central', 'cost' => '18000', 'mileage_km' => ''];
    $r = send($router, 'POST', '/maintenances', $mForm);
    $m1 = (int) (Database::selectOne('SELECT MAX(id) AS id FROM maintenance_records WHERE company_id = ?', [$tA->id()])['id'] ?? 0);
    $mr = row('maintenance_records', $m1);
    assertTest($r['status'] === 302 && $mr['status'] === 'planned' && (int) $mr['blocks_bus'] === 1 && $mr['starts_at'] === "{$d20} 08:00:00", "Maintenance planifiée : 09:00 locale enregistrée en 08:00 UTC", d($r));
    assertTest(audit('maintenance.created', $m1), "Audit maintenance.created enregistré");
    foreach (["/maintenances/{$m1}", "/maintenances/{$m1}/modifier"] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "GET {$path} -> 200", d($r));
    }
    $r = send($router, 'POST', '/maintenances', array_merge($mForm, ['ends_at' => "{$d20}T07:00"]));
    assertTest($r['status'] === 422, "Fin avant le début : 422", d($r));
    assertHtml($r, 'ne peut pas précéder', "Message : la fin ne peut pas précéder le début");
    $r = send($router, 'POST', '/maintenances', array_merge($mForm, ['starts_at' => 'demain']));
    assertTest($r['status'] === 422, "Date invalide : 422", d($r));
    $r = send($router, 'POST', '/maintenances', array_merge($mForm, ['status' => 'done']));
    assertTest($r['status'] === 422, "Préventive « déjà terminée » sans kilométrage : 422", d($r));
    assertHtml($r, 'obligatoire', "Message : kilométrage obligatoire pour une préventive terminée");

    $r = send($router, 'PUT', "/maintenances/{$m1}", array_merge($mForm, ['description' => 'Vidange + filtres']));
    assertTest($r['status'] === 302 && row('maintenance_records', $m1)['description'] === 'Vidange + filtres', "Modification d'une maintenance planifiée", d($r));
    $r = send($router, 'POST', "/maintenances/{$m1}/demarrer");
    assertTest($r['status'] === 302 && row('maintenance_records', $m1)['status'] === 'in_progress', "Démarrage : en cours", d($r));
    $r = send($router, 'POST', "/maintenances/{$m1}/demarrer");
    assertTest($r['status'] === 302, "Démarrer une maintenance déjà en cours : redirection avec message", d($r));
    assertFlash('planifiée', "Message flash : seule une maintenance planifiée démarre");
    $r = send($router, 'POST', "/maintenances/{$m1}/terminer", ['ends_at' => "{$d20}T12:00", 'cost' => '19500', 'mileage_km' => '']);
    assertTest($r['status'] === 422 && row('maintenance_records', $m1)['status'] === 'in_progress', "Terminer une préventive sans kilométrage : 422, reste en cours", d($r));
    assertHtml($r, 'obligatoire', "Message : kilométrage obligatoire");
    $r = send($router, 'POST', "/maintenances/{$m1}/terminer", ['ends_at' => "{$d20}T12:00", 'cost' => '19500', 'mileage_km' => '11000']);
    assertTest($r['status'] === 422 && (int) row('buses', $b2)['mileage_km'] === 12000, "Kilométrage inférieur à celui du bus : 422, bus inchangé", d($r));
    assertHtml($r, 'inférieur au kilométrage actuel', "Message : kilométrage inférieur au compteur du bus");
    $r = send($router, 'POST', "/maintenances/{$m1}/terminer", ['ends_at' => "{$d20}T12:00", 'cost' => '19500', 'mileage_km' => '12500']);
    $mr = row('maintenance_records', $m1);
    assertTest($r['status'] === 302 && $mr['status'] === 'done' && $mr['cost'] === '19500.00' && (int) $mr['mileage_km'] === 12500, "Maintenance terminée (coût 19 500, 12 500 km)", d($r));
    assertTest((int) row('buses', $b2)['mileage_km'] === 12500, "Le compteur du bus passe à 12 500 km");
    assertTest(audit('maintenance.completed', $m1), "Audit maintenance.completed enregistré");
    $r = send($router, 'GET', "/maintenances/{$m1}/modifier");
    assertTest($r['status'] === 302, "Modifier une maintenance terminée : redirigé avec message", d($r));
    assertFlash('plus modifiable', "Message flash : maintenance terminée non modifiable");
    $r = send($router, 'DELETE', "/maintenances/{$m1}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && row('maintenance_records', $m1)['deleted_at'] === null, "Une maintenance terminée ne se supprime pas", d($r));

    $r = send($router, 'POST', '/maintenances', array_merge($mForm, ['starts_at' => "{$day(25)}T09:00", 'ends_at' => "{$day(25)}T12:00", 'maintenance_type' => 'corrective']));
    $m2 = (int) Database::selectOne('SELECT MAX(id) AS id FROM maintenance_records WHERE company_id = ?', [$tA->id()])['id'];
    $r = send($router, 'POST', "/maintenances/{$m2}/annuler");
    assertTest($r['status'] === 302 && row('maintenance_records', $m2)['status'] === 'cancelled', "Annulation d'une maintenance planifiée", d($r));
    $r = send($router, 'DELETE', "/maintenances/{$m2}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && row('maintenance_records', $m2)['deleted_at'] !== null, "Maintenance annulée supprimée (suppression logique)", d($r));
    assertTest(audit('maintenance.deleted', $m2), "Audit maintenance.deleted enregistré");

    // ------------------------------------------------------------------ 4. Blocage d'affectation et conformité
    echo "\n[4/10] Affectation d'un bus : maintenance bloquante (51012) et conformité (assurance, contrôle technique)...\n";
    $route = network($tA);
    $deps  = new DepartureRepository($tA);
    $b3 = addBus($tA, 'L6C-M03');
    $dr = addDriver($tA, 'L6C-D01');
    $dA = $deps->createOneOff($route, $d20, '08:00');           // 08:00 - 12:00 locale
    $assign = static fn (int $dep, int $bus, int $drv): array => send($router, 'POST', "/departs/{$dep}/affecter", ['bus_id' => (string) $bus, 'primary_driver_id' => (string) $drv]);

    $r = $assign($dA, $b3, $dr);
    assertTest($r['status'] === 422 && row('departures', $dA)['bus_id'] === null, "Bus sans assurance : affectation refusée (422)", d($r));
    assertHtml($r, 'assurance', "Message : aucune assurance valide ne couvre ce bus");
    $insA->create(['bus_id' => $b3, 'insurer' => 'CAAT', 'policy_number' => 'POL-B3', 'starts_on' => $day(-30), 'expires_on' => $day(300)]);
    $r = $assign($dA, $b3, $dr);
    assertTest($r['status'] === 422, "Assurance valide mais pas de contrôle technique : 422", d($r));
    assertHtml($r, 'contrôle technique', "Message : contrôle technique absent, échoué ou expiré");
    $ctA->create(['bus_id' => $b3, 'inspected_on' => $day(-1), 'next_due_on' => $day(300), 'result' => 'failed']);
    $r = $assign($dA, $b3, $dr);
    assertTest($r['status'] === 422, "Dernier contrôle en échec : 422", d($r));
    $ctA->create(['bus_id' => $b3, 'inspected_on' => $day(0), 'next_due_on' => $day(300), 'result' => 'passed']);
    $shortBus = addBus($tA, 'L6C-SHORT');
    $insA->create(['bus_id' => $shortBus, 'insurer' => 'CAAT', 'policy_number' => 'POL-SH', 'starts_on' => $day(-300), 'expires_on' => $day(19)]);
    $ctA->create(['bus_id' => $shortBus, 'inspected_on' => $day(-1), 'next_due_on' => $day(300), 'result' => 'passed']);
    $r = $assign($dA, $shortBus, $dr);
    assertTest($r['status'] === 422, "Assurance qui expire avant le départ (J+19 pour J+20) : 422", d($r));
    $r = $assign($dA, $b3, $dr);
    assertTest($r['status'] === 302 && row('departures', $dA)['status'] === 'assigned', "Assurance et contrôle valides : le départ est affecté", d($r));

    $r = send($router, 'POST', '/maintenances', ['bus_id' => (string) $b3, 'maintenance_type' => 'corrective', 'status' => 'planned', 'starts_at' => "{$d20}T10:00", 'ends_at' => "{$d20}T11:00", 'blocks_bus' => '1', 'cost' => '0']);
    assertTest($r['status'] === 422, "Immobiliser un bus déjà affecté sur la période : 422", d($r));
    assertHtml($r, 'départ(s)', "Message : le bus est déjà engagé sur des départs");

    $b4 = addBus($tA, 'L6C-M04');
    addDocs($tA, $b4, $today);
    $d21 = $day(21);
    $r = send($router, 'POST', '/maintenances', ['bus_id' => (string) $b4, 'maintenance_type' => 'preventive', 'status' => 'planned', 'starts_at' => "{$d21}T08:00", 'ends_at' => "{$d21}T18:00", 'blocks_bus' => '1', 'cost' => '0']);
    $mBlock = (int) Database::selectOne('SELECT MAX(id) AS id FROM maintenance_records WHERE company_id = ?', [$tA->id()])['id'];
    assertTest($r['status'] === 302 && (int) row('maintenance_records', $mBlock)['blocks_bus'] === 1, "Maintenance bloquante programmée sur B4", d($r));
    $dZ = $deps->createOneOff($route, $d21, '09:00');
    $dr2 = addDriver($tA, 'L6C-D02');
    $r = $assign($dZ, $b4, $dr2);
    assertTest($r['status'] === 422 && row('departures', $dZ)['bus_id'] === null, "Affecter un bus en maintenance via l'écran : 422, rien d'écrit", d($r));
    assertHtml($r, 'immobilisé', "Message BUS_IN_MAINTENANCE en français");
    $dep = $deps->findOrFail($dZ);
    $errno = null;
    try {
        Database::execute('CALL sp_assert_bus_available(?, ?, ?, ?, ?, 0)', [$tA->id(), $dZ, $b4, $dep['scheduled_departure_at'], $dep['scheduled_arrival_at']]);
    } catch (PDOException $ex) {
        $errno = (int) ($ex->errorInfo[1] ?? 0);
    }
    assertTest($errno === 51012, "Le même refus au niveau SQL : code 51012", (string) $errno);
    $r = send($router, 'POST', "/maintenances/{$mBlock}/annuler");
    $r = $assign($dZ, $b4, $dr2);
    assertTest($r['status'] === 302 && (int) row('departures', $dZ)['bus_id'] === $b4, "Maintenance annulée : le bus peut être affecté", d($r));

    $expLic = addDriver($tA, 'L6C-LIC', null, $day(35));
    $dY = $deps->createOneOff($route, $day(40), '08:00');
    $r = send($router, 'POST', "/departs/{$dY}/affecter", ['bus_id' => (string) $b4, 'primary_driver_id' => (string) $expLic]);
    assertTest($r['status'] === 422, "Permis qui expire avant le départ : 422", d($r));
    assertHtml($r, 'permis', "Message : permis expiré avant la fin du départ");

    // ------------------------------------------------------------------ 5. Carburant
    echo "\n[5/10] Carburant (gestionnaire)...\n";
    $b5   = addBus($tA, 'L6C-F05', 20000);
    $drF  = addDriver($tA, 'L6C-DF');
    $now  = (new DateTimeImmutable('now', $tz))->modify('-2 days')->format('Y-m-d\TH:i');
    $fuel = ['bus_id' => (string) $b5, 'driver_id' => (string) $drF, 'filled_at' => $now, 'liters' => '40', 'unit_price' => '29.01', 'total_amount' => '', 'mileage_km' => '20100', 'station' => 'Naftal'];
    $r = send($router, 'POST', '/carburant', $fuel);
    $f1 = (int) (Database::selectOne('SELECT MAX(id) AS id FROM fuel_logs WHERE company_id = ?', [$tA->id()])['id'] ?? 0);
    $fr = row('fuel_logs', $f1);
    assertTest($r['status'] === 302 && $fr['total_amount'] === '1160.40' && (int) $fr['driver_id'] === $drF, "Plein enregistré : total calculé (1 160,40 DZD)", d($r));
    assertTest((int) row('buses', $b5)['mileage_km'] === 20100, "Le compteur du bus passe à 20 100 km");
    assertTest(audit('fuel.recorded', $f1), "Audit fuel.recorded enregistré");
    $r = send($router, 'POST', '/carburant', array_merge($fuel, ['total_amount' => '500', 'mileage_km' => '20200']));
    assertTest($r['status'] === 422, "Total incohérent : 422", d($r));
    assertHtml($r, 'ne correspond pas', "Message : le montant ne correspond pas aux litres × prix");
    $r = send($router, 'POST', '/carburant', array_merge($fuel, ['mileage_km' => '19000', 'filled_at' => (new DateTimeImmutable('now', $tz))->format('Y-m-d\TH:i')]));
    assertTest($r['status'] === 422 && (int) row('buses', $b5)['mileage_km'] === 20100, "Compteur qui recule : 422, bus inchangé", d($r));
    assertHtml($r, 'inférieur au kilométrage actuel', "Message : kilométrage inférieur");
    $r = send($router, 'POST', '/carburant', array_merge($fuel, ['liters' => '0']));
    assertTest($r['status'] === 422, "Zéro litre : 422", d($r));
    $r = send($router, 'POST', '/carburant', array_merge($fuel, ['unit_price' => '', 'total_amount' => '']));
    assertTest($r['status'] === 422, "Ni prix ni total : 422", d($r));
    $r = send($router, 'GET', '/carburant', [], true, ['bus_id' => (string) $b5]);
    assertTest($r['status'] === 200, "Liste filtrée par bus -> 200", d($r));
    assertHtml($r, '1 160,40', "La synthèse affiche le montant de la période");
    $r = send($router, 'GET', "/carburant/{$f1}/modifier");
    assertTest($r['status'] === 200, "GET /carburant/{id}/modifier -> 200", d($r));
    $r = send($router, 'PUT', "/carburant/{$f1}", array_merge($fuel, ['liters' => '50', 'total_amount' => '1450.50', 'mileage_km' => '20150']));
    assertTest($r['status'] === 302 && row('fuel_logs', $f1)['liters'] === '50.00', "Modification du plein (50 L)", d($r));
    $r = send($router, 'DELETE', "/carburant/{$f1}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && row('fuel_logs', $f1)['deleted_at'] !== null, "Suppression du plein (logique)", d($r));

    // ------------------------------------------------------------------ 6. Chauffeur : droits « own »
    echo "\n[6/10] Droits « _own » du chauffeur (carburant et incidents)...\n";
    if ($driverRole === null) {
        echo "  [IGNORÉ] Aucun rôle « chauffeur » (fuel.create_own, incidents.report, incidents.view_own) : tests _own sautés\n";
    } else {
        $uDrv    = makeUser($tA->id(), $driverRole, 'chauffeur');
        $drvSelf = addDriver($tA, 'L6C-SELF', $uDrv);
        $drvOther = addDriver($tA, 'L6C-OTHER');
        $uNoLink = makeUser($tA->id(), $driverRole, 'sanslien');

        // un incident d'un AUTRE chauffeur, créé par le gestionnaire
        $incOther = $inA->report(['type' => 'delay', 'severity' => 'minor', 'occurred_at' => gmdate('Y-m-d H:i:s', time() - 7200), 'description' => 'Retard d\'un collègue', 'driver_id' => $drvOther], $adminA);

        loginAs($uDrv);
        foreach (['/dashboard', '/carburant/nouveau', '/incidents', '/incidents/nouveau'] as $path) {
            $r = send($router, 'GET', $path);
            assertTest($r['status'] === 200, "Chauffeur : GET {$path} -> 200", d($r));
        }
        foreach (['/carburant', '/assurances', '/maintenances', '/documents', '/alertes', '/bus'] as $path) {
            $r = send($router, 'GET', $path);
            assertTest($r['error'] === 'ForbiddenException', "Chauffeur : GET {$path} interdit (403)", d($r));
        }
        // plein : le chauffeur envoyé par le formulaire est ignoré, c'est celui du compte qui est enregistré
        $r = send($router, 'POST', '/carburant', array_merge($fuel, ['driver_id' => (string) $drvOther, 'bus_id' => (string) $b5, 'mileage_km' => '20300', 'liters' => '30', 'total_amount' => '', 'unit_price' => '29']));
        $fOwn = (int) Database::selectOne('SELECT MAX(id) AS id FROM fuel_logs WHERE company_id = ?', [$tA->id()])['id'];
        assertTest($r['status'] === 302 && (int) row('fuel_logs', $fOwn)['driver_id'] === $drvSelf, "Plein du chauffeur : enregistré à son nom malgré un autre chauffeur dans le formulaire", d($r));
        assertTest((int) row('buses', $b5)['mileage_km'] === 20300, "Son plein met aussi à jour le compteur du bus");
        foreach ([['GET', "/carburant/{$fOwn}/modifier", []], ['PUT', "/carburant/{$fOwn}", $fuel], ['DELETE', "/carburant/{$fOwn}", ['confirm' => '1']]] as [$verb, $path, $fields]) {
            $r = send($router, $verb, $path, $fields);
            assertTest($r['error'] === 'ForbiddenException', "Chauffeur : {$verb} {$path} interdit (pas de fuel.edit / fuel.delete)", d($r));
        }

        // incidents
        $r = send($router, 'POST', '/incidents', ['type' => 'breakdown', 'severity' => 'major', 'occurred_at' => (new DateTimeImmutable('now', $tz))->modify('-1 hour')->format('Y-m-d\TH:i'),
            'description' => 'Panne de climatisation', 'bus_id' => (string) $b5, 'driver_id' => (string) $drvOther]);
        $iOwn = (int) Database::selectOne('SELECT MAX(id) AS id FROM incidents WHERE company_id = ?', [$tA->id()])['id'];
        $ir = row('incidents', $iOwn);
        assertTest($r['status'] === 302 && (int) $ir['driver_id'] === $drvSelf && (int) $ir['reported_by'] === $uDrv, "Incident du chauffeur : rattaché à son compte malgré un autre chauffeur dans le formulaire", d($r));
        $r = send($router, 'POST', '/incidents', ['type' => 'delay', 'severity' => 'minor', 'occurred_at' => (new DateTimeImmutable('now', $tz))->modify('-1 hour')->format('Y-m-d\TH:i'), 'description' => 'Retard', 'departure_id' => '1']);
        $iOwn2 = (int) Database::selectOne('SELECT MAX(id) AS id FROM incidents WHERE company_id = ?', [$tA->id()])['id'];
        assertTest($r['status'] === 302 && row('incidents', $iOwn2)['departure_id'] === null && (int) row('incidents', $iOwn2)['driver_id'] === $drvSelf, "Le chauffeur ne peut pas rattacher un incident à un départ de son choix", d($r));

        $r = send($router, 'GET', '/incidents');
        assertTest($r['status'] === 200, "Chauffeur : liste de ses incidents -> 200", d($r));
        if ($htmlReadable) {
            assertTest(str_contains($r['html'], 'Panne de climatisation') || str_contains($r['html'], '/incidents/' . $iOwn), "La liste contient son incident");
            assertTest(!str_contains($r['html'], '/incidents/' . $incOther . '"'), "La liste ne contient pas l'incident d'un autre chauffeur");
        }
        $r = send($router, 'GET', "/incidents/{$iOwn}");
        assertTest($r['status'] === 200, "Chauffeur : voir son incident -> 200", d($r));
        $r = send($router, 'GET', "/incidents/{$incOther}");
        assertTest($r['error'] === 'NotFoundException', "Chauffeur : incident d'un autre chauffeur -> 404", d($r));
        $r = send($router, 'GET', '/incidents', [], true, ['driver_id' => (string) $drvOther]);
        assertTest($r['status'] === 200 && (!$htmlReadable || !str_contains($r['html'], '/incidents/' . $incOther . '"')), "Chauffeur : le filtre driver_id de l'URL n'ouvre pas les incidents d'un autre", d($r));
        foreach ([['GET', "/incidents/{$iOwn}/modifier", []], ['POST', "/incidents/{$iOwn}/statut", ['status' => 'resolved', 'resolution' => 'x']], ['DELETE', "/incidents/{$iOwn}", ['confirm' => '1']]] as [$verb, $path, $fields]) {
            $r = send($router, $verb, $path, $fields);
            assertTest($r['error'] === 'ForbiddenException', "Chauffeur : {$verb} {$path} interdit", d($r));
        }

        loginAs($uNoLink);
        $r = send($router, 'GET', '/carburant/nouveau');
        assertTest($r['error'] === 'ForbiddenException', "Compte chauffeur non rattaché à une fiche : saisie de plein refusée", d($r));
        $before = (int) Database::selectOne('SELECT COUNT(*) AS n FROM incidents WHERE company_id = ?', [$tA->id()])['n'];
        $r = send($router, 'POST', '/incidents', ['type' => 'delay', 'severity' => 'minor', 'occurred_at' => (new DateTimeImmutable('now', $tz))->modify('-1 hour')->format('Y-m-d\TH:i'), 'description' => 'Test', 'bus_id' => (string) $b5]);
        assertTest($r['error'] === 'ForbiddenException' && (int) Database::selectOne('SELECT COUNT(*) AS n FROM incidents WHERE company_id = ?', [$tA->id()])['n'] === $before, "Compte non rattaché : déclaration d'incident refusée, rien créé", d($r));
        loginAs($adminA);
    }

    // ------------------------------------------------------------------ 7. Incidents (gestionnaire)
    echo "\n[7/10] Incidents (gestionnaire) : déclaration et cycle de vie...\n";
    $when = (new DateTimeImmutable('now', $tz))->modify('-2 hours')->format('Y-m-d\TH:i');
    $inc  = ['type' => 'breakdown', 'severity' => 'major', 'occurred_at' => $when, 'description' => 'Panne de turbo', 'bus_id' => (string) $b5, 'driver_id' => '', 'departure_id' => ''];
    $r = send($router, 'POST', '/incidents', array_merge($inc, ['bus_id' => '']));
    assertTest($r['status'] === 422, "Incident sans bus, chauffeur ni départ : 422", d($r));
    assertHtml($r, 'Rattachez', "Message : rattacher l'incident à un départ, un bus ou un chauffeur");
    $r = send($router, 'POST', '/incidents', array_merge($inc, ['type' => 'x']));
    assertTest($r['status'] === 422, "Type invalide : 422", d($r));
    $r = send($router, 'POST', '/incidents', array_merge($inc, ['occurred_at' => (new DateTimeImmutable('now', $tz))->modify('+3 days')->format('Y-m-d\TH:i')]));
    assertTest($r['status'] === 422, "Date dans le futur : 422", d($r));
    $r = send($router, 'POST', '/incidents', $inc);
    $i1 = (int) Database::selectOne('SELECT MAX(id) AS id FROM incidents WHERE company_id = ?', [$tA->id()])['id'];
    assertTest($r['status'] === 302 && row('incidents', $i1)['status'] === 'open' && (int) row('incidents', $i1)['reported_by'] === $adminA, "Incident déclaré (ouvert, déclarant enregistré)", d($r));
    assertTest(audit('incident.reported', $i1), "Audit incident.reported enregistré");
    $r = send($router, 'POST', '/incidents', array_merge($inc, ['bus_id' => '', 'departure_id' => (string) $dA]));
    $i2 = (int) Database::selectOne('SELECT MAX(id) AS id FROM incidents WHERE company_id = ?', [$tA->id()])['id'];
    assertTest($r['status'] === 302 && (int) row('incidents', $i2)['bus_id'] === $b3, "Incident rattaché à un départ : le bus du départ est repris", d($r));
    $r = send($router, 'GET', "/incidents/{$i1}");
    assertTest($r['status'] === 200, "GET /incidents/{id} -> 200", d($r));

    $r = send($router, 'POST', "/incidents/{$i1}/statut", ['status' => 'resolved', 'resolution' => '']);
    assertTest($r['status'] === 422 && row('incidents', $i1)['status'] === 'open', "Résoudre sans résolution : 422", d($r));
    assertHtml($r, 'Décrivez la résolution', "Message : résolution obligatoire");
    $r = send($router, 'POST', "/incidents/{$i1}/statut", ['status' => 'closed']);
    assertTest($r['status'] === 422, "open -> closed : 422", d($r));
    assertHtml($r, 'pas possible', "Message : changement de statut impossible");
    $r = send($router, 'POST', "/incidents/{$i1}/statut", ['status' => 'in_progress']);
    assertTest($r['status'] === 302 && row('incidents', $i1)['status'] === 'in_progress', "Incident pris en charge (en cours)", d($r));
    $r = send($router, 'POST', "/incidents/{$i1}/statut", ['status' => 'resolved', 'resolution' => 'Turbo remplacé']);
    assertTest($r['status'] === 302 && row('incidents', $i1)['status'] === 'resolved' && row('incidents', $i1)['resolved_at'] !== null, "Incident résolu (date et résolution enregistrées)", d($r));
    $r = send($router, 'POST', "/incidents/{$i1}/statut", ['status' => 'closed']);
    assertTest($r['status'] === 302 && row('incidents', $i1)['status'] === 'closed', "Incident clos", d($r));
    $r = send($router, 'GET', "/incidents/{$i1}/modifier");
    assertTest($r['status'] === 302, "Incident clos : modification refusée avec message", d($r));
    $r = send($router, 'POST', "/incidents/{$i1}/statut", ['status' => 'in_progress']);
    assertTest($r['status'] === 422, "Incident clos : plus de changement de statut", d($r));
    $r = send($router, 'PUT', "/incidents/{$i2}", ['type' => 'accident', 'severity' => 'critical', 'occurred_at' => $when, 'description' => 'Accrochage léger']);
    assertTest($r['status'] === 302 && row('incidents', $i2)['severity'] === 'critical', "Modification d'un incident ouvert", d($r));
    $r = send($router, 'GET', '/incidents', [], true, ['active' => '1', 'severity' => 'critical', 'bus_id' => ['x']]);
    assertTest($r['status'] === 200, "Liste filtrée avec paramètre tableau : aucune erreur", d($r));
    $r = send($router, 'DELETE', "/incidents/{$i2}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && row('incidents', $i2)['deleted_at'] !== null && audit('incident.deleted', $i2), "Suppression logique d'un incident (avec audit)", d($r));

    // ------------------------------------------------------------------ 8. Documents
    echo "\n[8/10] Documents : envoi sécurisé, téléchargement protégé, intégrité...\n";
    $tmp = sys_get_temp_dir() . '/l6crud_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0700, true);
    $mk = static function (string $name, string $content) use ($tmp): array {
        $p = $tmp . '/' . $name;
        file_put_contents($p, $content);
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)];
    };
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $form = static fn (array $extra = []): array => array_merge(['target_type' => 'bus', 'doc_type' => 'carte_grise', 'bus_id' => (string) $b1, 'driver_id' => '', 'other_id' => ''], $extra);

    $r = sendUpload($router, '/documents', $form(), $mk('carte-grise.pdf', $pdf));
    $doc1 = (int) (Database::selectOne('SELECT MAX(id) AS id FROM documents WHERE company_id = ?', [$tA->id()])['id'] ?? 0);
    $dr1  = row('documents', $doc1);
    assertTest($r['status'] === 302 && $doc1 > 0 && $dr1['mime_type'] === 'application/pdf' && (int) $dr1['bus_id'] === $b1, "PDF envoyé et rattaché au bus", d($r));
    $storage = Config::path('storage/documents') . '/' . $tA->id();
    $storedFiles[] = $storage . '/' . $dr1['stored_name'];
    assertTest(is_file($storage . '/' . $dr1['stored_name']) && $dr1['sha256'] === hash('sha256', $pdf), "Fichier stocké hors de public/ avec son empreinte SHA-256");
    assertTest(!str_starts_with((string) realpath($storage . '/' . $dr1['stored_name']), (string) realpath(Config::path('public')) . '/'), "Le fichier n'est pas dans public/");

    $r = sendUpload($router, '/documents', $form(), $mk('copie.pdf', $pdf));
    assertTest($r['status'] === 422, "Même fichier sur le même bus : 422", d($r));
    assertHtml($r, 'déjà rattaché', "Message : fichier déjà rattaché");
    $r = sendUpload($router, '/documents', $form(), $mk('faux.pdf', 'ceci est du texte'));
    assertTest($r['status'] === 422, "Texte déguisé en PDF : 422", d($r));
    assertHtml($r, 'Format non accepté', "Message : format non accepté");
    $r = sendUpload($router, '/documents', $form(), $mk('shell.png', '<?php system($_GET["c"]); ?>'));
    assertTest($r['status'] === 422, "Script PHP déguisé en image : 422", d($r));
    $big = $mk('gros.pdf', "%PDF-1.4\n" . str_repeat('A', 5 * 1024 * 1024 + 10));
    $r = sendUpload($router, '/documents', $form(), $big);
    assertTest($r['status'] === 422, "Fichier de plus de 5 Mo : 422", d($r));
    assertHtml($r, 'taille maximale', "Message : taille maximale dépassée");
    $r = sendUpload($router, '/documents', $form(), null);
    assertTest($r['status'] === 422, "Aucun fichier : 422", d($r));
    assertHtml($r, 'Choisissez un fichier', "Message : choisir un fichier");
    $r = sendUpload($router, '/documents', $form(), ['name' => 'x.pdf', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]);
    assertTest($r['status'] === 422, "Erreur d'envoi PHP (taille serveur dépassée) : 422", d($r));
    assertHtml($r, 'taille autorisée', "Message : taille autorisée par le serveur");
    $r = sendUpload($router, '/documents', $form(['bus_id' => '']), $mk('n1.pdf', $pdf . "\n% n1"));
    assertTest($r['status'] === 422, "Cible bus sans bus choisi : 422", d($r));
    $r = sendUpload($router, '/documents', $form(['doc_type' => 'zzz']), $mk('n2.pdf', $pdf . "\n% n2"));
    assertTest($r['status'] === 422, "Type de document inconnu : 422", d($r));
    $busB = addBus($tB, 'L6C-B01');
    $r = sendUpload($router, '/documents', $form(['bus_id' => (string) $busB]), $mk('n3.pdf', $pdf . "\n% n3"));
    assertTest($r['error'] === 'NotFoundException', "Cible d'une autre entreprise : 404", d($r));
    $r = sendUpload($router, '/documents', $form(), $mk('n4.pdf', $pdf . "\n% n4"));
    $docDup = (int) Database::selectOne('SELECT MAX(id) AS id FROM documents WHERE company_id = ?', [$tA->id()])['id'];
    if ($r['status'] === 302) {
        $storedFiles[] = $storage . '/' . row('documents', $docDup)['stored_name'];
    }
    $r = sendUpload($router, '/documents', ['target_type' => 'policy', 'doc_type' => 'assurance', 'bus_id' => '', 'driver_id' => '', 'other_id' => (string) $p1], $mk('assurance.png', $png));
    $docPng = (int) Database::selectOne('SELECT MAX(id) AS id FROM documents WHERE company_id = ?', [$tA->id()])['id'];
    $storedFiles[] = $storage . '/' . row('documents', $docPng)['stored_name'];
    assertTest($r['status'] === 302 && row('documents', $docPng)['mime_type'] === 'image/png' && (int) row('documents', $docPng)['policy_id'] === $p1, "Image PNG rattachée à une police d'assurance", d($r));

    foreach (["/documents/{$doc1}", "/documents/{$doc1}/telecharger", "/documents/{$docPng}/voir"] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "GET {$path} -> 200", d($r));
    }
    $r = send($router, 'GET', "/documents/{$doc1}/voir");
    assertTest($r['status'] === 302, "Un PDF ne s'affiche pas dans la page : redirigé vers le téléchargement", d($r));
    $plan = (new DocumentController())->prepareDownload($doc1, false);
    $headers = implode("\n", $plan['headers']);
    assertTest(str_contains($headers, 'Content-Disposition: attachment') && str_contains($headers, 'nosniff') && str_contains($headers, 'Content-Type: application/pdf'), "Téléchargement : pièce jointe, nosniff, type détecté");
    assertTest(str_contains($headers, "default-src 'none'") && str_contains($headers, 'no-store') && str_contains($headers, 'Content-Length: ' . strlen($pdf)), "Téléchargement : CSP restrictive, pas de cache, taille exacte");
    assertTest(!str_contains($headers, $dr1['stored_name']) && str_contains($headers, 'carte-grise.pdf'), "Le nom réel stocké n'est jamais exposé, le nom d'origine sert au téléchargement");
    assertTest(str_contains(implode("\n", (new DocumentController())->prepareDownload($docPng, true)['headers']), 'Content-Disposition: inline'), "Image : affichage dans la page (inline) possible");
    assertTest(audit('document.uploaded', $doc1), "Audit document.uploaded enregistré");

    $r = send($router, 'POST', "/documents/{$doc1}/verifier");
    assertTest($r['status'] === 302, "Vérification d'intégrité", d($r));
    assertFlash('intact', "Message flash : fichier intact");
    $orig = (string) file_get_contents($storedFiles[0]);
    file_put_contents($storedFiles[0], $orig . ' altéré');
    send($router, 'POST', "/documents/{$doc1}/verifier");
    assertFlash('ATTENTION', "Fichier modifié : alerte d'intégrité");
    file_put_contents($storedFiles[0], $orig);

    $r = send($router, 'DELETE', "/documents/{$docPng}");
    assertTest($r['status'] === 302 && $dcA->find($docPng) !== null, "Suppression sans confirmation : le document reste", d($r));
    $r = send($router, 'DELETE', "/documents/{$docPng}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $dcA->find($docPng) === null && is_file($storedFiles[count($storedFiles) - 1]), "Suppression logique : le document disparaît, le fichier est conservé", d($r));
    $r = send($router, 'GET', "/documents/{$docPng}/telecharger");
    assertTest($r['error'] === 'NotFoundException', "Téléchargement d'un document supprimé : 404", d($r));
    $r = send($router, 'GET', '/documents', [], true, ['target_type' => 'bus', 'doc_type' => 'carte_grise', 'q' => ['x']]);
    assertTest($r['status'] === 200, "Liste filtrée avec paramètre tableau : aucune erreur", d($r));
    assertHtml($r, 'carte-grise.pdf', "La liste affiche le nom du fichier");

    // ------------------------------------------------------------------ 9. Alertes et tableau de bord
    echo "\n[9/10] Alertes du parc et tableau de bord...\n";
    $bOil = addBus($tA, 'L6C-OIL', 14600);
    $mtA->schedule(['bus_id' => $bOil, 'maintenance_type' => 'preventive', 'starts_at' => gmdate('Y-m-d H:i:s', time() - 90 * 86400), 'status' => 'done', 'mileage_km' => 10000]);
    $r = send($router, 'GET', '/alertes');
    assertTest($r['status'] === 200, "GET /alertes -> 200", d($r));
    assertHtml($r, 'Vidange à prévoir dans 400 km', "Alerte de vidange : 400 km restants (dernière vidange à 10 000 km, compteur à 14 600 km)");
    assertHtml($r, 'L6C-OIL', "L'alerte nomme le bus");
    assertHtml($r, '/maintenances/nouveau?bus_id=' . $bOil, "L'alerte propose de programmer la vidange");
    $r = send($router, 'GET', '/alertes', [], true, ['severity' => 'critical']);
    assertTest($r['status'] === 200 && (!$htmlReadable || !str_contains($r['html'], 'Vidange à prévoir dans 400 km')), "Filtre « critique » : l'alerte à surveiller disparaît", d($r));
    $r = send($router, 'GET', '/alertes', [], true, ['severity' => ['x']]);
    assertTest($r['status'] === 200, "Filtre de gravité en tableau : aucune erreur", d($r));
    $fuA->record(['bus_id' => $bOil, 'filled_at' => gmdate('Y-m-d H:i:s'), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 15100]);
    $r = send($router, 'GET', '/alertes');
    assertHtml($r, 'Vidange dépassée de 100 km', "Après un plein à 15 100 km : vidange dépassée de 100 km");
    $r = send($router, 'GET', '/dashboard');
    assertTest($r['status'] === 200, "Tableau de bord avec alertes -> 200", d($r));
    assertHtml($r, 'Parc : alertes et suivi', "Le tableau de bord affiche le bloc d'alertes du parc");
    assertHtml($r, 'critique(s)', "Le tableau de bord résume les alertes par gravité");
    assertHtml($r, '/alertes', "Le tableau de bord renvoie vers les alertes");

    // ------------------------------------------------------------------ 10. Isolation et permissions
    echo "\n[10/10] Isolation entre entreprises et permissions...\n";
    $insB = new InsurancePolicyRepository($tB);
    $pB   = $insB->create(['bus_id' => $busB, 'insurer' => 'CAAT', 'policy_number' => 'POL-B', 'starts_on' => $day(-30), 'expires_on' => $day(300)]);
    $cB   = (new TechnicalInspectionRepository($tB))->create(['bus_id' => $busB, 'inspected_on' => $day(-30), 'next_due_on' => $day(300), 'result' => 'passed']);
    $mB   = (new MaintenanceRepository($tB))->schedule(['bus_id' => $busB, 'maintenance_type' => 'corrective', 'starts_at' => gmdate('Y-m-d H:i:s', time() + 5 * 86400)]);
    $fB   = (new FuelLogRepository($tB))->record(['bus_id' => $busB, 'filled_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'liters' => '10', 'unit_price' => '29']);
    $iB   = (new IncidentRepository($tB))->report(['type' => 'other', 'severity' => 'minor', 'occurred_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'description' => 'Incident B', 'bus_id' => $busB], makeUser($tB->id(), (int) $adminRole['id'], 'adminb'));
    $storageB = Config::path('storage/documents');
    $uploaderB = makeUser($tB->id(), (int) $adminRole['id'], 'uplb');
    $svcDocB = new App\Services\DocumentService($tB);
    $docB = $svcDocB->store($mk('b.pdf', $pdf . "\n% doc de B")['tmp_name'], 'b.pdf', 'bus', $busB, 'autre', $uploaderB);
    $storedFiles[] = $storageB . '/' . $tB->id() . '/' . row('documents', $docB)['stored_name'];

    loginAs($adminA);
    $ins = ['insurer' => 'X', 'policy_number' => 'XX', 'starts_on' => $day(-1), 'expires_on' => $day(100), 'status' => 'active'];
    $cases = [
        ['GET', "/assurances/{$pB}/modifier", []], ['PUT', "/assurances/{$pB}", $ins], ['DELETE', "/assurances/{$pB}", ['confirm' => '1']],
        ['GET', "/controles-techniques/{$cB}/modifier", []], ['DELETE', "/controles-techniques/{$cB}", ['confirm' => '1']],
        ['GET', "/maintenances/{$mB}", []], ['GET', "/maintenances/{$mB}/modifier", []], ['POST', "/maintenances/{$mB}/demarrer", []],
        ['POST', "/maintenances/{$mB}/terminer", ['mileage_km' => '1']], ['POST', "/maintenances/{$mB}/annuler", []], ['DELETE', "/maintenances/{$mB}", ['confirm' => '1']],
        ['GET', "/carburant/{$fB}/modifier", []], ['DELETE', "/carburant/{$fB}", ['confirm' => '1']],
        ['GET', "/incidents/{$iB}", []], ['GET', "/incidents/{$iB}/modifier", []], ['POST', "/incidents/{$iB}/statut", ['status' => 'in_progress']], ['DELETE', "/incidents/{$iB}", ['confirm' => '1']],
        ['GET', "/documents/{$docB}", []], ['GET', "/documents/{$docB}/telecharger", []], ['GET', "/documents/{$docB}/voir", []],
        ['POST', "/documents/{$docB}/verifier", []], ['DELETE', "/documents/{$docB}", ['confirm' => '1']],
    ];
    foreach ($cases as [$verb, $path, $fields]) {
        $r = send($router, $verb, $path, $fields);
        assertTest($r['error'] === 'NotFoundException', "{$verb} {$path} (ressource d'une autre entreprise) -> 404", d($r));
    }
    $r = send($router, 'POST', '/assurances', array_merge($pol, ['policy_number' => 'POL-X', 'bus_id' => (string) $busB]));
    assertTest($r['error'] === 'NotFoundException', "Assurance sur le bus d'une autre entreprise -> 404", d($r));
    $r = send($router, 'POST', '/carburant', array_merge($fuel, ['bus_id' => (string) $busB]));
    assertTest($r['error'] === 'NotFoundException', "Plein sur le bus d'une autre entreprise -> 404", d($r));
    $r = send($router, 'POST', '/incidents', array_merge($inc, ['bus_id' => (string) $busB]));
    assertTest($r['error'] === 'NotFoundException', "Incident sur le bus d'une autre entreprise -> 404", d($r));
    assertTest(row('insurance_policies', $pB)['deleted_at'] === null && row('maintenance_records', $mB)['status'] === 'planned' && row('documents', $docB)['deleted_at'] === null && row('incidents', $iB)['status'] === 'open', "Les ressources de l'entreprise B sont intactes");

    if ($readRole === null) {
        echo "  [IGNORÉ] Aucun rôle en lecture seule sur le parc (compliance.view, maintenance.view, documents.view sans droit d'écriture) : tests de lecture seule sautés\n";
    } else {
        loginAs(makeUser($tA->id(), $readRole, 'lecture'));
        foreach (['/assurances', '/controles-techniques', '/maintenances', '/documents', '/alertes', '/carburant'] as $path) {
            $r = send($router, 'GET', $path);
            assertTest($r['status'] === 200, "Rôle lecture seule : GET {$path} -> 200", d($r));
        }
        $before = $insA->count();
        foreach ([
            ['GET', '/assurances/nouveau', []], ['POST', '/assurances', $pol], ['PUT', "/assurances/{$p1}", $ins], ['DELETE', "/assurances/{$p1}", ['confirm' => '1']],
            ['POST', '/controles-techniques', $ctp], ['GET', '/maintenances/nouveau', []], ['POST', "/maintenances/{$m1}/annuler", []], ['DELETE', "/maintenances/{$m1}", ['confirm' => '1']],
            ['GET', '/carburant/nouveau', []], ['POST', '/carburant', $fuel], ['GET', '/incidents/nouveau', []], ['POST', '/incidents', $inc],
            ['GET', '/documents/nouveau', []], ['POST', '/documents', $form()], ['DELETE', "/documents/{$doc1}", ['confirm' => '1']],
        ] as [$verb, $path, $fields]) {
            $r = send($router, $verb, $path, $fields);
            assertTest($r['error'] === 'ForbiddenException', "Rôle lecture seule : {$verb} {$path} interdit (403)", d($r));
        }
        assertTest($insA->count() === $before && $dcA->find($doc1) !== null, "Aucune modification faite par le rôle lecture seule");
        $r = send($router, 'GET', "/documents/{$doc1}/telecharger");
        assertTest($r['status'] === 200, "Rôle lecture seule : le téléchargement reste autorisé (documents.view)", d($r));
    }

    $platform = Database::selectOne("SELECT id FROM users WHERE user_type = 'platform' AND status = 'active' AND deleted_at IS NULL LIMIT 1");
    if ($platform === null) {
        echo "  [IGNORÉ] Aucun super admin : test du compte plateforme sauté (exécutez seed_super_admin.php)\n";
    } else {
        loginAs((int) $platform['id']);
        foreach (['/assurances', '/maintenances', '/carburant', '/incidents', '/documents', '/alertes'] as $path) {
            $r = send($router, 'GET', $path);
            assertTest($r['error'] === 'ForbiddenException', "Compte plateforme : GET {$path} interdit (zone réservée aux entreprises)", d($r));
        }
    }
    loginAs(null);
} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . get_class($e) . ' : ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

// nettoyage : fichiers de test écrits dans storage/documents et fichiers temporaires
foreach (isset($tA, $tB) ? [$tA->id(), $tB->id()] : [] as $companyId) {
    $dir = Config::path('storage/documents') . '/' . $companyId;
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
}
foreach ($storedFiles as $f) {
    @unlink($f);
}
if (isset($tmp) && is_dir($tmp)) {
    foreach (glob($tmp . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
}

echo "\n=======================================================\n";
echo "Résultat Lot 6 - Etape 2 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Écrans du parc (conformité, maintenance, carburant, incidents, documents, alertes) 100% VALIDÉS !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
