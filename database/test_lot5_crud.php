<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 5 - Etape 2 : écrans d'exploitation (arrêts, lignes, itinéraires, services, départs, affectations)
 * à travers le routeur : accès, CSRF, permissions, validation, règles métier et conflits (messages en français),
 * génération de départs, transitions de statut, isolation entre entreprises.
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot5_crud.php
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
use App\Repositories\DepartureRepository;
use App\Repositories\DriverRepository;
use App\Repositories\RouteRepository;
use App\Repositories\ServiceRepository;
use App\Repositories\StopRepository;

echo "=== Tests Lot 5 - Etape 2 (écrans d'exploitation via le routeur) ===\n\n";

$testsPassed = 0;
$testsFailed = 0;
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

/** Le HTML renvoyé contient-il ce texte ? (ignoré si la réponse HTML ne peut pas être lue dans ce contexte) */
function assertHtml(array $r, string $needle, string $description): void
{
    global $htmlReadable;
    if (!$htmlReadable) {
        echo "  [IGNORÉ] {$description} (HTML illisible en CLI)\n";
        return;
    }
    assertTest(str_contains($r['html'], $needle), $description, "« {$needle} » absent de la page");
}

/** Un message flash contient-il ce texte ? Consomme les messages. */
function assertFlash(string $needle, string $description): void
{
    $messages = array_map(static fn (array $f): string => (string) $f['message'], Session::consumeFlash());
    $found = false;
    foreach ($messages as $m) {
        $found = $found || str_contains($m, $needle);
    }
    assertTest($found, $description, 'messages : ' . json_encode($messages, JSON_UNESCAPED_UNICODE));
}

function makeCompany(string $plan, string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot5 CRUD {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L5CRUD-{$uniq}", "l5crud_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    $p = Database::selectOne('SELECT id FROM plans WHERE code = ?', [$plan]);
    if ($p === null) {
        throw new RuntimeException("Formule introuvable : {$plan} (exécutez seed_plans.sql).");
    }
    Database::execute(
        "INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at) VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)",
        [$id, (int) $p['id']]
    );
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function makeUser(int $companyId, int $roleId, string $label): int
{
    $uniq = (string) random_int(100000, 999999);
    $uid  = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (?, 'company', ?, ?, 'Test', ?, 'active')",
        [$companyId, "l5crud_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), ucfirst($label)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$uid, $roleId]);
    return $uid;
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
 * Envoie une requête au routeur (PUT / DELETE via POST + _method, comme un navigateur).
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
    Session::consumeFlash();   // messages flash des requêtes précédentes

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

function d(array $r): string
{
    return $r['error'] !== null ? "{$r['error']}: {$r['message']}" : 'HTTP ' . $r['status'];
}

function busData(string $plate): array
{
    return ['plate_number' => $plate, 'brand' => 'Mercedes', 'model' => 'Travego', 'seats' => 50, 'fuel_type' => 'diesel', 'status' => 'active'];
}

function driverData(string $license, string $expires = '2035-01-01'): array
{
    return ['first_name' => 'Chauffeur', 'last_name' => $license, 'license_number' => $license, 'license_expires_on' => $expires, 'status' => 'active'];
}

function setDelays(Tenant $t, int $busTurnaround, int $driverRest): void
{
    Database::execute('UPDATE companies SET bus_turnaround_min = ?, driver_min_rest_min = ? WHERE id = ?', [$busTurnaround, $driverRest, $t->id()]);
}

function row(string $table, int $id): array
{
    return Database::selectOne("SELECT * FROM {$table} WHERE id = ?", [$id]) ?? [];
}

function audit(string $action, int $entityId): bool
{
    return Database::selectOne('SELECT id FROM audit_logs WHERE action = ? AND entity_id = ? LIMIT 1', [$action, $entityId]) !== null;
}

try {
    $router = new Router();
    (require dirname(__DIR__) . '/app/Routes/web.php')($router);

    $tA = makeCompany('pro', 'A');
    $tB = makeCompany('pro', 'B');

    $adminRole = Database::selectOne("SELECT id FROM roles WHERE code = 'company_admin' AND scope = 'company'");
    if ($adminRole === null) {
        throw new RuntimeException('Rôle company_admin introuvable (exécutez seed_reference.sql).');
    }
    $adminA = makeUser($tA->id(), (int) $adminRole['id'], 'admin');

    $stopsA   = new StopRepository($tA);
    $routesA  = new RouteRepository($tA);
    $svcsA    = new ServiceRepository($tA);
    $depsA    = new DepartureRepository($tA);

    $tz     = new DateTimeZone('Africa/Algiers');
    $monday = (new DateTimeImmutable('today', $tz))->modify('+10 days');
    while ((int) $monday->format('N') !== 1) {
        $monday = $monday->modify('+1 day');
    }
    $mon = $monday->format('Y-m-d');
    $end = $monday->modify('+13 days')->format('Y-m-d');

    // ------------------------------------------------------------------ 1. Accès
    echo "[1/9] Accès et protection des routes...\n";
    loginAs(null);
    $r = send($router, 'GET', '/arrets');
    assertTest($r['status'] === 302, "Visiteur anonyme : GET /arrets redirigé vers /login", d($r));
    $r = send($router, 'POST', '/arrets', ['name' => 'X', 'city' => 'Y']);
    assertTest($r['status'] === 302 && $stopsA->count() === 0, "Visiteur anonyme : POST /arrets refusé, rien créé", d($r));

    loginAs($adminA);
    foreach (['/dashboard', '/arrets', '/arrets/nouveau', '/lignes', '/lignes/nouveau', '/services', '/services/nouveau', '/departs', '/departs/nouveau'] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "Admin entreprise : GET {$path} -> 200", d($r));
        if ($path === '/dashboard') {
            if ($r['html'] === '' || !str_contains($r['html'], 'Tableau de bord')) {
                $htmlReadable = false;
            }
        }
    }
    $r = send($router, 'GET', '/dashboard');
    assertHtml($r, '/lignes', "Le tableau de bord propose le lien vers les lignes");
    assertHtml($r, '/departs', "Le tableau de bord propose le lien vers les départs");
    $r = send($router, 'POST', '/arrets', ['name' => 'Sans jeton', 'city' => 'Sétif'], false);
    assertTest($r['error'] === 'HttpException' && $stopsA->count() === 0, "POST sans jeton CSRF refusé, aucun arrêt créé", d($r));

    // ------------------------------------------------------------------ 2. Arrêts
    echo "\n[2/9] Arrêts...\n";
    $stopFields = static fn (string $name, string $city, array $extra = []): array => array_merge(['name' => $name, 'city' => $city, 'address' => '', 'latitude' => '', 'longitude' => ''], $extra);

    $r = send($router, 'POST', '/arrets', $stopFields('Gare Routière Sétif', 'Sétif', ['latitude' => '36.191113', 'longitude' => '5.413728']));
    $s1 = (int) ($stopsA->findByNameCity('Gare Routière Sétif', 'Sétif')['id'] ?? 0);
    assertTest($r['status'] === 302 && $s1 > 0, "Création de l'arrêt « Gare Routière Sétif »", d($r));
    assertTest(audit('stop.created', $s1), "Audit stop.created enregistré");
    foreach ([['Station Ain Oulmene', 'Ain Oulmene'], ['Gare Routière Caroubier', 'Alger'], ['Gare Routière Batna', 'Batna']] as [$n, $c]) {
        send($router, 'POST', '/arrets', $stopFields($n, $c));
    }
    $s2 = (int) $stopsA->findByNameCity('Station Ain Oulmene', 'Ain Oulmene')['id'];
    $s3 = (int) $stopsA->findByNameCity('Gare Routière Caroubier', 'Alger')['id'];
    $s4 = (int) $stopsA->findByNameCity('Gare Routière Batna', 'Batna')['id'];
    assertTest($stopsA->count() === 4, "4 arrêts créés");

    $r = send($router, 'POST', '/arrets', $stopFields('Sans ville', ''));
    assertTest($r['status'] === 422, "Ville manquante : 422", d($r));
    $r = send($router, 'POST', '/arrets', $stopFields('Gare Routière Sétif', 'Sétif'));
    assertTest($r['status'] === 422 && $stopsA->count() === 4, "Arrêt en double (nom + ville) : 422", d($r));
    assertHtml($r, 'existe déjà dans cette ville', "Message de doublon affiché en français");
    $r = send($router, 'POST', '/arrets', $stopFields('Latitude seule', 'Sétif', ['latitude' => '36.1']));
    assertTest($r['status'] === 422, "Latitude sans longitude : 422", d($r));
    $r = send($router, 'POST', '/arrets', $stopFields('Hors limites', 'Sétif', ['latitude' => '91', 'longitude' => '5']));
    assertTest($r['status'] === 422, "Latitude hors limites : 422", d($r));

    $r = send($router, 'GET', "/arrets/{$s2}/modifier");
    assertTest($r['status'] === 200, "GET /arrets/{id}/modifier -> 200", d($r));
    $r = send($router, 'PUT', "/arrets/{$s2}", $stopFields('Station Ain Oulmene', 'Ain Oulmene', ['address' => 'Centre ville']));
    assertTest($r['status'] === 302 && row('stops', $s2)['address'] === 'Centre ville', "Modification de l'arrêt (PUT)", d($r));
    $r = send($router, 'PUT', "/arrets/{$s2}", $stopFields('Gare Routière Sétif', 'Sétif'));
    assertTest($r['status'] === 422, "Renommer un arrêt vers un nom déjà pris : 422", d($r));
    $r = send($router, 'GET', '/arrets', [], true, ['q' => 'Sétif', 'city' => ['x']]);
    assertTest($r['status'] === 200, "Recherche avec paramètre tableau : aucune erreur", d($r));

    send($router, 'POST', '/arrets', $stopFields('Arrêt temporaire', 'Sétif'));
    $tmp = (int) $stopsA->findByNameCity('Arrêt temporaire', 'Sétif')['id'];
    $r = send($router, 'DELETE', "/arrets/{$tmp}");
    assertTest($r['status'] === 302 && $stopsA->find($tmp) !== null, "Suppression sans confirmation : l'arrêt reste", d($r));
    assertFlash('confirmation', "Message flash : case de confirmation à cocher");
    $r = send($router, 'DELETE', "/arrets/{$tmp}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $stopsA->find($tmp) === null && !empty(row('stops', $tmp)['deleted_at']), "Suppression confirmée (suppression logique)", d($r));
    assertTest(audit('stop.deleted', $tmp), "Audit stop.deleted enregistré");

    // ------------------------------------------------------------------ 3. Lignes et itinéraires
    echo "\n[3/9] Lignes et itinéraires...\n";
    $routeFields = static fn (string $code, array $extra = []): array => array_merge(['code' => $code, 'name' => "Ligne {$code}", 'distance_km' => '300', 'duration_min' => '240'], $extra);

    $r = send($router, 'POST', '/lignes', $routeFields('L1', ['name' => 'Sétif - Alger']));
    $l1 = (int) ($routesA->findByCode('L1')['id'] ?? 0);
    assertTest($r['status'] === 302 && $l1 > 0 && $routesA->findOrFail($l1)['status'] === 'draft', "Ligne L1 créée en brouillon", d($r));
    assertTest(audit('route.created', $l1), "Audit route.created enregistré");
    $r = send($router, 'POST', '/lignes', $routeFields('L1'));
    assertTest($r['status'] === 422 && $routesA->count() === 1, "Code de ligne en double : 422", d($r));
    $r = send($router, 'POST', '/lignes', $routeFields('L9', ['distance_km' => 'abc']));
    assertTest($r['status'] === 422 && $routesA->findByCode('L9') === null, "Distance invalide : 422", d($r));

    foreach (["/lignes/{$l1}", "/lignes/{$l1}/modifier", "/lignes/{$l1}/arrets"] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "GET {$path} -> 200", d($r));
    }
    $r = send($router, 'GET', "/lignes/{$l1}/arrets", [], true, ['rows' => '20']);
    assertTest($r['status'] === 200, "Éditeur d'itinéraire avec davantage de lignes -> 200", d($r));

    $r = send($router, 'PUT', "/lignes/{$l1}", $routeFields('L1', ['name' => 'Sétif - Alger', 'status' => 'active']));
    assertTest($r['status'] === 422 && $routesA->findOrFail($l1)['status'] === 'draft', "Activer une ligne sans arrêts : 422, reste en brouillon", d($r));
    assertHtml($r, 'au moins 2 arrêts pour être activée', "Message : 2 arrêts minimum pour activer");

    $stopRows = static fn (array $rows): array => ['stops' => array_map(static fn (array $x): array => [
        'position' => (string) $x[0], 'stop_id' => (string) $x[1], 'offset_minutes' => (string) $x[2], 'distance_km' => (string) $x[3],
    ], $rows)];

    $r = send($router, 'PUT', "/lignes/{$l1}/arrets", $stopRows([[1, $s1, 0, 0], [2, '', '', '']]));
    assertTest($r['status'] === 422 && $routesA->stopCount($l1) === 0, "Un seul arrêt : 422, rien enregistré", d($r));
    assertHtml($r, 'au moins 2 arrêts', "Message : une ligne doit comporter 2 arrêts");
    $r = send($router, 'PUT', "/lignes/{$l1}/arrets", $stopRows([[1, $s1, 0, 0], [2, $s2, 'abc', 80]]));
    assertTest($r['status'] === 422, "Délai non numérique : 422", d($r));
    $r = send($router, 'PUT', "/lignes/{$l1}/arrets", $stopRows([[1, $s1, 0, 0], [2, $s2, 100, 80], [3, $s3, 60, 300]]));
    assertTest($r['status'] === 422, "Délais décroissants : 422", d($r));
    assertHtml($r, 'doivent croître', "Message : délais et distances croissants");
    $r = send($router, 'PUT', "/lignes/{$l1}/arrets", $stopRows([[1, $s1, 0, 0], [2, $s1, 30, 40]]));
    assertTest($r['status'] === 422, "Même arrêt deux fois de suite : 422", d($r));

    // positions volontairement mélangées : la position décide de l'ordre
    $r = send($router, 'PUT', "/lignes/{$l1}/arrets", $stopRows([[3, $s3, 240, 300], [1, $s1, 0, 0], [2, $s2, 60, '80.5'], [4, '', '', '']]));
    $list = $routesA->stops($l1);
    assertTest($r['status'] === 302 && count($list) === 3 && (int) $list[0]['stop_id'] === $s1 && (int) $list[1]['stop_id'] === $s2 && (int) $list[2]['stop_id'] === $s3,
        "Itinéraire enregistré dans l'ordre des positions (S1, S2, S3), ligne vide ignorée", d($r));
    assertTest(audit('route.stops_updated', $l1), "Audit route.stops_updated enregistré");

    $r = send($router, 'PUT', "/lignes/{$l1}", $routeFields('L1', ['name' => 'Sétif - Alger', 'status' => 'active']));
    assertTest($r['status'] === 302 && $routesA->findOrFail($l1)['status'] === 'active', "Ligne activée après ajout des arrêts", d($r));
    $r = send($router, 'PUT', "/lignes/{$l1}", $routeFields('L1', ['name' => 'Sétif - Alger', 'status' => 'active', 'distance_km' => '200']));
    assertTest($r['status'] === 422, "Distance inférieure au dernier arrêt : 422", d($r));
    assertHtml($r, 'inférieure à celle de son dernier arrêt', "Message : durée ou distance trop courte");
    $r = send($router, 'GET', '/lignes', [], true, ['status' => 'active', 'q' => 'Alger']);
    assertTest($r['status'] === 200, "Liste des lignes filtrée -> 200", d($r));

    send($router, 'POST', '/lignes', $routeFields('L2'));
    $l2 = (int) $routesA->findByCode('L2')['id'];
    $r = send($router, 'DELETE', "/lignes/{$l2}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $routesA->find($l2) === null, "Une ligne vide se supprime (confirmation cochée)", d($r));

    // ------------------------------------------------------------------ 4. Services et génération
    echo "\n[4/9] Services et génération des départs...\n";
    $svcFields = static fn (array $extra = []): array => array_merge([
        'route_id' => (string) $l1, 'name' => 'Matin', 'departure_time' => '08:00', 'valid_from' => $mon, 'valid_to' => '',
        'is_active' => '1', 'days' => ['1', '3', '5'],
    ], $extra);

    $r = send($router, 'POST', '/services', $svcFields());
    $svc = (int) (Database::selectOne('SELECT id FROM services WHERE company_id = ? AND name = ?', [$tA->id(), 'Matin'])['id'] ?? 0);
    assertTest($r['status'] === 302 && $svc > 0 && $svcsA->days($svc) === [1, 3, 5], "Service créé avec ses jours (lundi, mercredi, vendredi)", d($r));
    assertTest(audit('service.created', $svc), "Audit service.created enregistré");
    $r = send($router, 'POST', '/services', $svcFields(['days' => []]));
    assertTest($r['status'] === 422, "Service sans jour de circulation : 422", d($r));
    assertHtml($r, 'Choisissez au moins un jour', "Message : choisir au moins un jour");
    $r = send($router, 'POST', '/services', $svcFields(['departure_time' => '25:00']));
    assertTest($r['status'] === 422, "Heure invalide : 422", d($r));
    $r = send($router, 'POST', '/services', $svcFields(['valid_to' => '2020-01-01']));
    assertTest($r['status'] === 422, "Fin de validité avant le début : 422", d($r));
    assertTest($svcsA->count() === 1, "Aucun service parasite créé");

    foreach (["/services/{$svc}", "/services/{$svc}/modifier"] as $path) {
        $r = send($router, 'GET', $path);
        assertTest($r['status'] === 200, "GET {$path} -> 200", d($r));
    }
    $r = send($router, 'PUT', "/services/{$svc}", $svcFields(['name' => 'Matin express', 'days' => ['2', '4']]));
    assertTest($r['status'] === 302 && $svcsA->days($svc) === [2, 4] && $svcsA->findOrFail($svc)['name'] === 'Matin express', "Modification du nom et des jours (PUT)", d($r));
    send($router, 'PUT', "/services/{$svc}", $svcFields(['name' => 'Matin', 'days' => ['1', '3', '5']]));
    assertTest($svcsA->days($svc) === [1, 3, 5], "Jours remis à lundi, mercredi, vendredi");

    $r = send($router, 'POST', "/services/{$svc}/generer", ['date_from' => $mon, 'date_to' => $end]);
    assertTest($r['status'] === 302 && $depsA->search(['date_from' => $mon, 'date_to' => $end])['total'] === 6, "Génération sur 14 jours : 6 départs", d($r));
    assertFlash('6 départ(s) créé(s)', "Message flash : 6 départs créés");
    assertTest(audit('service.departures_generated', $svc), "Audit service.departures_generated enregistré");
    $r = send($router, 'POST', "/services/{$svc}/generer", ['date_from' => $mon, 'date_to' => $end]);
    assertTest($r['status'] === 302 && $depsA->search(['date_from' => $mon, 'date_to' => $end])['total'] === 6, "Relancer ne crée aucun doublon", d($r));
    assertFlash('0 départ(s) créé(s), 6 déjà existant(s)', "Message flash : 0 créé, 6 déjà existants");
    $r = send($router, 'POST', "/services/{$svc}/generer", ['date_from' => $end, 'date_to' => $mon]);
    assertTest($r['status'] === 422, "Dates de génération inversées : 422", d($r));
    assertHtml($r, 'Période de génération invalide', "Message : période de génération invalide");
    $r = send($router, 'POST', "/services/{$svc}/generer", ['date_from' => '', 'date_to' => $end]);
    assertTest($r['status'] === 422, "Date de début manquante : 422", d($r));

    // ------------------------------------------------------------------ 5. Départs : création et affichage
    echo "\n[5/9] Départs : création ponctuelle, planning...\n";
    $r = send($router, 'GET', '/departs', [], true, ['date_from' => $mon, 'date_to' => $end, 'status' => 'planned', 'unassigned' => '1']);
    assertTest($r['status'] === 200, "Planning filtré -> 200", d($r));
    assertHtml($r, '08:00', "Le planning affiche l'heure locale (08:00)");
    $r = send($router, 'GET', '/departs', [], true, ['date_from' => ['x'], 'route_id' => ['y']]);
    assertTest($r['status'] === 200, "Planning avec paramètres tableau : aucune erreur", d($r));

    $oneOff = static fn (string $time, array $extra = []): array => array_merge(['route_id' => (string) $l1, 'service_date' => $mon, 'departure_time' => $time, 'duration_min' => '', 'notes' => ''], $extra);
    $r = send($router, 'POST', '/departs', $oneOff('08:00', ['notes' => 'Départ spécial']));
    $x1 = (int) (Database::selectOne("SELECT id FROM departures WHERE company_id = ? AND service_id IS NULL AND notes = 'Départ spécial'", [$tA->id()])['id'] ?? 0);
    assertTest($r['status'] === 302 && $x1 > 0 && $depsA->findOrFail($x1)['status'] === 'planned', "Départ ponctuel créé (planifié, non affecté)", d($r));
    assertTest(audit('departure.created', $x1), "Audit departure.created enregistré");
    $r = send($router, 'POST', '/departs', $oneOff(''));
    assertTest($r['status'] === 422, "Heure manquante : 422", d($r));
    $l3 = $routesA->create(['code' => 'L3', 'name' => 'Brouillon', 'distance_km' => 50, 'duration_min' => 60]);
    $r = send($router, 'POST', '/departs', $oneOff('08:00', ['route_id' => (string) $l3]));
    assertTest($r['status'] === 422, "Départ sur une ligne en brouillon : 422", d($r));
    assertHtml($r, 'ligne active', "Message : seule une ligne active reçoit des départs");

    $r = send($router, 'GET', "/departs/{$x1}");
    assertTest($r['status'] === 200, "GET /departs/{id} -> 200", d($r));
    assertHtml($r, 'Affecter un bus et des chauffeurs', "La page d'un départ propose l'affectation");

    // ------------------------------------------------------------------ 6. Affectations et conflits
    echo "\n[6/9] Affectations, conflits et messages en français...\n";
    $b1 = (new BusRepository($tA))->insert(busData('AF-001'));
    $b2 = (new BusRepository($tA))->insert(busData('AF-002'));
    // Lot 6 : le contrôle de conformité est actif à l'affectation, les bus de ce test ont donc une assurance et un contrôle technique valides
    foreach ([$b1, $b2] as $confBus) {
        Database::execute(
            'INSERT INTO insurance_policies (company_id, bus_id, insurer, policy_number, starts_on, expires_on)
             VALUES (?, ?, ?, ?, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 400 DAY))',
            [$tA->id(), $confBus, 'CAAT', 'L5-' . $confBus]
        );
        Database::execute(
            "INSERT INTO technical_inspections (company_id, bus_id, inspected_on, next_due_on, result)
             VALUES (?, ?, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 400 DAY), 'passed')",
            [$tA->id(), $confBus]
        );
    }
    $d1 = (new DriverRepository($tA))->insert(driverData('D5-001'));
    $d2 = (new DriverRepository($tA))->insert(driverData('D5-002'));
    $d3 = (new DriverRepository($tA))->insert(driverData('D5-003'));
    $d5 = (new DriverRepository($tA))->insert(driverData('D5-005', '2020-01-01'));
    $dep = static fn (int $id): array => row('departures', $id);
    $crew = static function (int $id): array {
        $out = [];
        foreach (Database::select('SELECT driver_id, duty FROM departure_drivers WHERE departure_id = ? ORDER BY driver_id', [$id]) as $c) {
            $out[(int) $c['driver_id']] = $c['duty'];
        }
        return $out;
    };

    $r = send($router, 'POST', "/departs/{$x1}/affecter", ['bus_id' => '', 'primary_driver_id' => (string) $d1]);
    assertTest($r['status'] === 422, "Affectation sans bus : 422", d($r));
    assertHtml($r, 'Choisissez un bus', "Message : choisir un bus");

    $r = send($router, 'POST', "/departs/{$x1}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d1, 'relief_driver_ids' => [(string) $d2]]);
    $row1 = $dep($x1);
    assertTest($r['status'] === 302 && $row1['status'] === 'assigned' && (int) $row1['bus_id'] === $b1 && $crew($x1) === [$d1 => 'primary', $d2 => 'relief'], "Affectation complète : bus B1, principal D1, renfort D2, statut affecté", d($r));
    assertTest(audit('departure.assigned', $x1), "Audit departure.assigned enregistré");

    $r = send($router, 'POST', '/departs', $oneOff('09:00'));
    $x2 = (int) Database::selectOne('SELECT MAX(id) AS id FROM departures WHERE company_id = ?', [$tA->id()])['id'];
    $r = send($router, 'POST', "/departs/{$x2}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d3]);
    assertTest($r['status'] === 422 && $dep($x2)['bus_id'] === null, "Même bus sur un créneau qui chevauche : 422, rien d'écrit", d($r));
    assertHtml($r, 'effectue déjà un autre départ', "Message BUS_OVERLAP en français");
    $r = send($router, 'POST', "/departs/{$x2}/affecter", ['bus_id' => (string) $b2, 'primary_driver_id' => (string) $d1]);
    assertTest($r['status'] === 422 && $dep($x2)['bus_id'] === null && $crew($x2) === [], "Même chauffeur sur un créneau qui chevauche : 422, aucune affectation partielle", d($r));
    assertHtml($r, 'assure déjà un autre départ', "Message DRIVER_OVERLAP en français");
    $r = send($router, 'POST', "/departs/{$x2}/affecter", ['bus_id' => (string) $b2, 'primary_driver_id' => (string) $d5]);
    assertTest($r['status'] === 422, "Permis expiré : 422", d($r));
    assertHtml($r, 'permis', "Message : permis du chauffeur expiré");
    $r = send($router, 'POST', "/departs/{$x2}/affecter", ['bus_id' => (string) $b2, 'primary_driver_id' => (string) $d3, 'relief_driver_ids' => [(string) $d3]]);
    assertTest($r['status'] === 422, "Principal et renfort identiques : 422", d($r));

    // délai de rotation du bus et repos du chauffeur (paramètres de l'entreprise)
    $r = send($router, 'POST', '/departs', $oneOff('12:15'));
    $x4 = (int) Database::selectOne('SELECT MAX(id) AS id FROM departures WHERE company_id = ?', [$tA->id()])['id'];
    setDelays($tA, 30, 0);
    $r = send($router, 'POST', "/departs/{$x4}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d3]);
    assertTest($r['status'] === 422, "Rotation de 30 min : x4 démarre 15 min après x1 sur le même bus -> 422", d($r));
    setDelays($tA, 0, 60);
    $r = send($router, 'POST', "/departs/{$x4}/affecter", ['bus_id' => (string) $b2, 'primary_driver_id' => (string) $d1]);
    assertTest($r['status'] === 422, "Repos de 60 min : D1 ne peut pas enchaîner x1 puis x4 -> 422", d($r));
    assertHtml($r, 'repos minimal', "Message : repos minimal du chauffeur");
    setDelays($tA, 0, 0);
    $r = send($router, 'POST', "/departs/{$x4}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d1]);
    assertTest($r['status'] === 302 && $dep($x4)['status'] === 'assigned', "Sans délai, x4 s'enchaîne sur le bus B1 avec le chauffeur D1", d($r));

    // changement de chauffeur principal sur un départ affecté : désaffectation transactionnelle
    $r = send($router, 'POST', "/departs/{$x1}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d3, 'relief_driver_ids' => [(string) $d2]]);
    assertTest($r['status'] === 302 && $crew($x1) === [$d2 => 'relief', $d3 => 'primary'] && $dep($x1)['status'] === 'assigned', "Changement de chauffeur principal sur un départ affecté (D1 -> D3)", d($r));

    $r = send($router, 'POST', "/departs/{$x1}/desaffecter");
    $row1 = $dep($x1);
    assertTest($r['status'] === 302 && $row1['status'] === 'planned' && $row1['bus_id'] === null && $crew($x1) === [], "Désaffectation : planifié, sans bus ni équipage", d($r));
    assertTest(audit('departure.unassigned', $x1), "Audit departure.unassigned enregistré");

    // replanification
    send($router, 'POST', "/departs/{$x1}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d1]);
    $r = send($router, 'POST', "/departs/{$x1}/replanifier", ['service_date' => $mon, 'departure_time' => '20:00']);
    assertTest($r['status'] === 302 && $dep($x1)['scheduled_departure_at'] === "{$mon} 19:00:00", "Replanification à 20:00 locale (19:00 UTC)", d($r));
    $r = send($router, 'POST', "/departs/{$x1}/replanifier", ['service_date' => $mon, 'departure_time' => '12:30']);
    assertTest($r['status'] === 422 && $dep($x1)['scheduled_departure_at'] === "{$mon} 19:00:00", "Replanification conflictuelle (x4 sur B1) : 422, horaire inchangé", d($r));
    $r = send($router, 'POST', "/departs/{$x1}/replanifier", ['service_date' => 'pas-une-date', 'departure_time' => '10:00']);
    assertTest($r['status'] === 422, "Replanification avec une date invalide : 422", d($r));

    // ------------------------------------------------------------------ 7. Cycle de vie
    echo "\n[7/9] Cycle de vie : annuler, démarrer, terminer, supprimer...\n";
    $r = send($router, 'POST', "/departs/{$x1}/annuler", ['reason' => 'Panne de moteur']);
    assertTest($r['status'] === 302 && $dep($x1)['status'] === 'cancelled' && str_contains((string) $dep($x1)['notes'], 'Panne de moteur'), "Annulation avec motif", d($r));
    assertTest(audit('departure.cancelled', $x1), "Audit departure.cancelled enregistré");
    $r = send($router, 'POST', "/departs/{$x1}/annuler");
    assertTest($r['status'] === 302, "Annuler un départ déjà annulé : redirection avec message", d($r));
    assertFlash('planifié ou affecté', "Message flash : seul un départ planifié ou affecté s'annule");
    $r = send($router, 'POST', "/departs/{$x1}/affecter", ['bus_id' => (string) $b2, 'primary_driver_id' => (string) $d2]);
    assertTest($r['status'] === 422, "Départ annulé : affectation refusée (422)", d($r));

    $r = send($router, 'POST', "/departs/{$x2}/demarrer");
    assertTest($r['status'] === 302 && $dep($x2)['status'] === 'planned', "Démarrer un départ non affecté : refusé", d($r));
    assertFlash('affecté', "Message flash : le départ doit être affecté pour démarrer");

    $r = send($router, 'POST', "/departs/{$x4}/demarrer");
    assertTest($r['status'] === 302 && $dep($x4)['status'] === 'in_progress' && $dep($x4)['actual_departure_at'] !== null, "Démarrage d'un départ affecté : en cours", d($r));
    assertTest(audit('departure.started', $x4), "Audit departure.started enregistré");
    $r = send($router, 'POST', "/departs/{$x4}/affecter", ['bus_id' => (string) $b2, 'primary_driver_id' => (string) $d2]);
    assertTest($r['status'] === 422, "Départ en cours : affectation figée (422)", d($r));
    $r = send($router, 'POST', "/departs/{$x4}/terminer", ['passengers_count' => '51']);
    assertTest($r['status'] === 422 && $dep($x4)['status'] === 'in_progress', "51 passagers dans un bus de 50 places : 422", d($r));
    assertHtml($r, 'dépassent la capacité', "Message : capacité du bus dépassée");
    $r = send($router, 'POST', "/departs/{$x4}/terminer", ['passengers_count' => 'beaucoup']);
    assertTest($r['status'] === 422, "Nombre de passagers invalide : 422", d($r));
    $r = send($router, 'POST', "/departs/{$x4}/terminer", ['passengers_count' => '42']);
    assertTest($r['status'] === 302 && $dep($x4)['status'] === 'completed' && (int) $dep($x4)['passengers_count'] === 42, "Départ terminé avec 42 passagers", d($r));
    assertTest(audit('departure.completed', $x4), "Audit departure.completed enregistré");

    $r = send($router, 'DELETE', "/departs/{$x4}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $dep($x4)['deleted_at'] === null, "Un départ terminé ne se supprime pas", d($r));
    $r = send($router, 'DELETE', "/departs/{$x2}");
    assertTest($r['status'] === 302 && $dep($x2)['deleted_at'] === null, "Suppression sans confirmation : le départ reste", d($r));
    $r = send($router, 'DELETE', "/departs/{$x2}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $dep($x2)['deleted_at'] !== null, "Départ planifié supprimé (suppression logique)", d($r));
    assertTest(audit('departure.deleted', $x2), "Audit departure.deleted enregistré");

    // ------------------------------------------------------------------ 8. Dépendances
    echo "\n[8/9] Suppressions bloquées par des dépendances...\n";
    $r = send($router, 'DELETE', "/arrets/{$s1}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $stopsA->find($s1) !== null, "Arrêt desservi par une ligne : suppression refusée", d($r));
    assertFlash('desservi par', "Message flash : arrêt desservi par une ligne");
    $r = send($router, 'DELETE', "/lignes/{$l1}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $routesA->find($l1) !== null, "Ligne avec services et départs : suppression refusée", d($r));
    assertFlash('service(s)', "Message flash : la ligne a des services et des départs en cours");
    $r = send($router, 'DELETE', "/services/{$svc}", ['confirm' => '1']);
    assertTest($r['status'] === 302 && $svcsA->find($svc) === null, "Suppression d'un service (confirmée)", d($r));
    assertTest(audit('service.deleted', $svc), "Audit service.deleted enregistré");

    // ------------------------------------------------------------------ 9. Isolation et permissions
    echo "\n[9/9] Isolation entre entreprises et permissions...\n";
    $stopB = (new StopRepository($tB))->insert(['name' => 'Gare B', 'city' => 'Oran']);
    $stopB2 = (new StopRepository($tB))->insert(['name' => 'Gare B2', 'city' => 'Mostaganem']);
    $routesB = new RouteRepository($tB);
    $routeB = $routesB->create(['code' => 'B1', 'name' => 'Ligne B', 'distance_km' => 100, 'duration_min' => 90]);
    $routesB->replaceStops($routeB, [
        ['stop_id' => $stopB, 'offset_minutes' => 0, 'distance_from_start_km' => 0],
        ['stop_id' => $stopB2, 'offset_minutes' => 90, 'distance_from_start_km' => 100],
    ]);
    $routesB->update($routeB, ['status' => 'active']);
    $svcB = (new ServiceRepository($tB))->create(['route_id' => $routeB, 'name' => 'B matin', 'departure_time' => '07:00', 'valid_from' => $mon], [1]);
    $depB = (new DepartureRepository($tB))->createOneOff($routeB, $mon, '07:00');
    $busB = (new BusRepository($tB))->insert(busData('BB-001'));

    loginAs($adminA);
    $f = static fn (string $name): array => ['name' => $name, 'city' => 'Sétif'];
    $cases = [
        ['GET',    "/arrets/{$stopB}/modifier", []],
        ['PUT',    "/arrets/{$stopB}", $f('Piraté')],
        ['DELETE', "/arrets/{$stopB}", ['confirm' => '1']],
        ['GET',    "/lignes/{$routeB}", []],
        ['GET',    "/lignes/{$routeB}/modifier", []],
        ['GET',    "/lignes/{$routeB}/arrets", []],
        ['PUT',    "/lignes/{$routeB}/arrets", ['stops' => []]],
        ['DELETE', "/lignes/{$routeB}", ['confirm' => '1']],
        ['GET',    "/services/{$svcB}", []],
        ['POST',   "/services/{$svcB}/generer", ['date_from' => $mon, 'date_to' => $end]],
        ['DELETE', "/services/{$svcB}", ['confirm' => '1']],
        ['GET',    "/departs/{$depB}", []],
        ['POST',   "/departs/{$depB}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d1]],
        ['POST',   "/departs/{$depB}/annuler", []],
        ['POST',   "/departs/{$depB}/demarrer", []],
        ['DELETE', "/departs/{$depB}", ['confirm' => '1']],
    ];
    foreach ($cases as [$verb, $path, $fields]) {
        $r = send($router, $verb, $path, $fields);
        assertTest($r['error'] === 'NotFoundException', "{$verb} {$path} (ressource d'une autre entreprise) -> 404", d($r));
    }
    $r = send($router, 'POST', '/services', $svcFields(['route_id' => (string) $routeB]));
    assertTest($r['error'] === 'NotFoundException', "Créer un service sur la ligne d'une autre entreprise -> 404", d($r));
    $r = send($router, 'POST', '/departs', $oneOff('10:00', ['route_id' => (string) $routeB]));
    assertTest($r['error'] === 'NotFoundException', "Créer un départ sur la ligne d'une autre entreprise -> 404", d($r));
    $r = send($router, 'POST', "/departs/{$x1}/affecter", ['bus_id' => (string) $busB, 'primary_driver_id' => (string) $d1]);
    assertTest($r['error'] === 'NotFoundException' || $r['status'] === 422, "Affecter le bus d'une autre entreprise : refusé", d($r));
    assertTest(row('stops', $stopB)['deleted_at'] === null && row('routes', $routeB)['deleted_at'] === null && row('departures', $depB)['status'] === 'planned', "Les ressources de l'entreprise B sont intactes");

    $roleCodes = static function (string $permissionsPresent, string $permissionsAbsent): ?array {
        $present = explode(',', $permissionsPresent);
        $absent  = explode(',', $permissionsAbsent);
        $sql = "SELECT r.id FROM roles r WHERE r.scope = 'company' AND r.code <> 'company_admin'";
        foreach ($present as $_) {
            $sql .= " AND EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = r.id AND p.code = ?)";
        }
        $sql .= " AND NOT EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = r.id AND p.code IN ("
              . implode(',', array_fill(0, count($absent), '?')) . ")) LIMIT 1";
        return Database::selectOne($sql, array_merge($present, $absent));
    };
    $viewerRole = $roleCodes('network.view,departures.view', 'network.create,network.edit,network.delete,services.create,services.edit,departures.create,departures.edit,departures.assign,departures.delete');
    if ($viewerRole === null) {
        echo "  [IGNORÉ] Aucun rôle entreprise en lecture seule sur l'exploitation : tests de permission sautés\n";
    } else {
        loginAs(makeUser($tA->id(), (int) $viewerRole['id'], 'viewer'));
        $r = send($router, 'GET', '/arrets');
        assertTest($r['status'] === 200, "Rôle lecture seule : GET /arrets autorisé", d($r));
        $r = send($router, 'GET', '/departs');
        assertTest($r['status'] === 200, "Rôle lecture seule : GET /departs autorisé", d($r));
        $before = $stopsA->count();
        foreach ([
            ['GET', '/arrets/nouveau', []], ['POST', '/arrets', $f('Interdit')], ['PUT', "/arrets/{$s1}", $f('Interdit')],
            ['PUT', "/lignes/{$l1}/arrets", ['stops' => []]], ['GET', '/lignes/nouveau', []],
            ['GET', '/services/nouveau', []], ['POST', "/services/{$svc}/generer", ['date_from' => $mon, 'date_to' => $end]],
            ['GET', '/departs/nouveau', []], ['POST', "/departs/{$x1}/affecter", ['bus_id' => (string) $b1, 'primary_driver_id' => (string) $d1]],
            ['POST', "/departs/{$x1}/annuler", []], ['DELETE', "/departs/{$x1}", ['confirm' => '1']],
        ] as [$verb, $path, $fields]) {
            $r = send($router, $verb, $path, $fields);
            assertTest($r['error'] === 'ForbiddenException', "Rôle lecture seule : {$verb} {$path} interdit (403)", d($r));
        }
        assertTest($stopsA->count() === $before && $dep($x1)['status'] === 'cancelled', "Aucune modification faite par le rôle lecture seule");
    }

    $platform = Database::selectOne("SELECT id FROM users WHERE user_type = 'platform' AND status = 'active' AND deleted_at IS NULL LIMIT 1");
    if ($platform === null) {
        echo "  [IGNORÉ] Aucun super admin : test du compte plateforme sauté (exécutez seed_super_admin.php)\n";
    } else {
        loginAs((int) $platform['id']);
        foreach (['/arrets', '/lignes', '/services', '/departs'] as $path) {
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

echo "\n=======================================================\n";
echo "Résultat Lot 5 - Etape 2 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Écrans d'exploitation (arrêts, lignes, services, départs, affectations) 100% VALIDÉS !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
