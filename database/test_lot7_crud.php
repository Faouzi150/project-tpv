<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 7 - Partie 2 : écrans Finances à travers le routeur (tableau de bord et KPIs DZD,
 * transactions manuelles, catégories, exports CSV) : droits d'accès (finances.view / create /
 * edit / delete, stats.view_finance, stats.view_all), CSRF, validation, protection des
 * transactions automatiques (plein / maintenance modifiés à la source, sans double comptage),
 * en-têtes et contenu des CSV (BOM UTF-8, anti-injection de formules), isolation stricte
 * entre entreprises (404).
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_crud.php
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
use App\Repositories\FinanceRepository;
use App\Repositories\FuelLogRepository;
use App\Repositories\MaintenanceRepository;
use App\Repositories\RouteRepository;
use App\Repositories\TransactionCategoryRepository;
use App\Repositories\TransactionRepository;

echo "=== Tests Lot 7 - Partie 2 (Finances via le routeur) ===\n\n";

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

function feq(float $a, float $b): bool
{
    return abs($a - $b) < 0.005;
}

function makeCompany(string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot7 CRUD {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L7CRUD-{$uniq}", "l7crud_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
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
        [$companyId, "l7crud_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), ucfirst($label)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$uid, $roleId]);
    return $uid;
}

/** Rôle entreprise de test avec exactement les permissions demandées. */
function makeRole(string $label, array $permissions): int
{
    $code = 't7_' . $label . '_' . random_int(100000, 999999);
    $id   = Database::insert("INSERT INTO roles (code, name, scope) VALUES (?, ?, 'company')", [$code, 'Test Lot7 ' . $label]);
    foreach ($permissions as $permission) {
        Database::execute(
            'INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE code = ?',
            [$id, $permission]
        );
    }
    return $id;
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
 * @return array{status: int|null, error: string|null, message: string, html: string, headers: array<string, string|null>}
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
        $headers  = [
            'Content-Type'           => $response->getHeader('Content-Type'),
            'Content-Disposition'    => $response->getHeader('Content-Disposition'),
            'X-Content-Type-Options' => $response->getHeader('X-Content-Type-Options'),
            'Location'               => $response->getHeader('Location'),
        ];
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
        return ['status' => $response->status(), 'error' => null, 'message' => '', 'html' => $html, 'headers' => $headers];
    } catch (Throwable $e) {
        return ['status' => null, 'error' => (new ReflectionClass($e))->getShortName(), 'message' => $e->getMessage(), 'html' => '', 'headers' => []];
    }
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

try {
    $router = new Router();
    (require dirname(__DIR__) . '/app/Routes/web.php')($router);

    $tA = makeCompany('A');
    $tB = makeCompany('B');
    $today = (new DateTimeImmutable('today', new DateTimeZone('Africa/Algiers')))->format('Y-m-d');
    $prevMonthDate = (new DateTimeImmutable('first day of this month'))->modify('-1 month')->modify('+14 days')->format('Y-m-d');
    $prevMonth     = substr($prevMonthDate, 0, 7);

    $roleRow = static function (string $code): int {
        $r = Database::selectOne("SELECT id FROM roles WHERE code = ? AND scope = 'company'", [$code]);
        if ($r === null) {
            throw new RuntimeException("Rôle « {$code} » introuvable (exécutez seed_reference.sql).");
        }
        return (int) $r['id'];
    };

    $adminA   = makeUser($tA->id(), $roleRow('company_admin'), 'admin');
    $comptaA  = makeUser($tA->id(), $roleRow('accountant'), 'compta');
    $viewerA  = makeUser($tA->id(), makeRole('viewer', ['finances.view', 'stats.view_finance']), 'viewer');
    $opsA     = makeUser($tA->id(), makeRole('ops', ['stats.view_operations']), 'ops');
    $adminB   = makeUser($tB->id(), $roleRow('company_admin'), 'adminb');

    // ------------------------------------------------------------- préparation A
    $catsA      = new TransactionCategoryRepository($tA);
    $txA        = new TransactionRepository($tA);
    $finA       = new FinanceRepository($tA);
    $paymentId  = (int) $txA->paymentMethods()[0]['id'];
    $catIncome  = $catsA->create(['name' => 'Recettes billetterie', 'type' => 'income']);
    $catExpense = $catsA->create(['name' => 'Fournitures bureau', 'type' => 'expense']);
    $catFuel    = (int) $catsA->findOrCreate('Carburant', 'expense')['id'];
    $catMaint   = (int) $catsA->findOrCreate('Entretien & Réparations', 'expense')['id'];

    $bus1 = addBus($tA, 'L7-CRUD-1', 5000);
    $bus2 = addBus($tA, 'L7-CRUD-2', 0);
    $busE = addBus($tA, 'L7-CRUD-3', 0);
    Database::execute('UPDATE buses SET fleet_number = ? WHERE id = ?', ['=2+5+cmd', $busE]);   // test anti-injection CSV

    $routesA = new RouteRepository($tA);
    $route1  = $routesA->create(['code' => 'L7-R1', 'name' => 'Sétif — Alger (test)', 'distance_km' => 300, 'duration_min' => 240]);
    $routesA->create(['code' => 'L7-R2', 'name' => '=2+5+cmd', 'distance_km' => 10, 'duration_min' => 60]);   // test anti-injection CSV

    $incomeId  = $txA->create(['category_id' => $catIncome, 'payment_method_id' => $paymentId, 'amount' => '123456.00', 'transaction_date' => $today, 'description' => 'TEST-REC-1'], $adminA);
    $expenseId = $txA->create(['category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '23456.00', 'transaction_date' => $today, 'description' => 'TEST-DEP-1', 'bus_id' => $bus1], $adminA);
    $txA->create(['category_id' => $catIncome, 'payment_method_id' => $paymentId, 'amount' => '77777.00', 'transaction_date' => $prevMonthDate, 'description' => 'TEST-REC-OLD'], $adminA);

    $ovToday = static fn (): array => $finA->overview($today, $today);

    // ------------------------------------------------------------- [1] Tableau de bord et KPIs
    echo "\n[1/9] Tableau de bord financier et KPIs DZD...\n";

    loginAs(null);
    $r = send($router, 'GET', '/finances');
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/login', "Non connecté : /finances redirige vers /login", d($r));

    loginAs($adminA);
    $r = send($router, 'GET', '/finances', [], true, ['date_from' => $today, 'date_to' => $today]);
    assertTest($r['status'] === 200, "Admin : tableau de bord accessible", d($r));
    assertHtml($r, '123 456,00 DZD', "KPI recettes du jour affichées");
    assertHtml($r, '23 456,00 DZD', "KPI dépenses du jour affichées");
    assertHtml($r, '100 000,00 DZD', "KPI résultat net affiché");
    assertHtml($r, 'Recettes billetterie', "Répartition par catégorie affichée");
    assertHtml($r, 'L7-CRUD-1', "Rentabilité par bus affichée");
    assertHtml($r, 'L7-CRUD-2', "Bus sans activité présent dans le bilan");
    assertHtml($r, '—', "Valeurs indéfinies affichées « — » (pas de division par zéro)");

    $r = send($router, 'GET', '/finances', [], true, ['month' => $prevMonth]);
    assertTest($r['status'] === 200, "Filtre mois : page accessible", d($r));
    assertHtml($r, '77 777,00 DZD', "Filtre mois : recettes du mois précédent");
    assertTest(!str_contains($r['html'], '123 456,00'), "Filtre mois : les recettes du mois en cours sont absentes");

    loginAs($comptaA);
    $r = send($router, 'GET', '/finances');
    assertTest($r['status'] === 200, "Comptable (stats.view_finance + finances.view) : tableau de bord accessible", d($r));

    loginAs($viewerA);
    $r = send($router, 'GET', '/finances');
    assertTest($r['status'] === 200, "Lecture seule finances.view : tableau de bord accessible", d($r));

    loginAs($opsA);
    $r = send($router, 'GET', '/finances');
    assertTest($r['error'] === 'ForbiddenException', "stats.view_operations seul : tableau de bord refusé (403)", d($r));

    // ------------------------------------------------------------- [2] Permissions et CSRF
    echo "\n[2/9] Droits en écriture et protection CSRF...\n";

    loginAs($viewerA);
    $r = send($router, 'GET', '/finances/transactions', [], true, ['date_from' => $today, 'date_to' => $today]);
    assertTest($r['status'] === 200, "Lecture seule : liste des transactions accessible", d($r));
    $r = send($router, 'GET', '/finances/categories');
    assertTest($r['status'] === 200, "Lecture seule : catégories accessibles", d($r));
    $r = send($router, 'GET', '/finances/transactions/nouvelle');
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule : formulaire de création refusé (403)", d($r));
    $r = send($router, 'POST', '/finances/transactions', ['category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '10', 'transaction_date' => $today]);
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule : création de transaction refusée (403)", d($r));
    $r = send($router, 'PUT', "/finances/transactions/{$expenseId}", ['category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '10', 'transaction_date' => $today]);
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule : modification refusée (403)", d($r));
    $r = send($router, 'DELETE', "/finances/transactions/{$expenseId}", ['confirm' => '1']);
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule : suppression refusée (403)", d($r));
    $r = send($router, 'POST', '/finances/categories', ['name' => 'TEST-SHOULD-FAIL', 'type' => 'expense']);
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule : création de catégorie refusée (403)", d($r));

    loginAs($opsA);
    $r = send($router, 'GET', '/finances/transactions');
    assertTest($r['error'] === 'ForbiddenException', "stats.view_operations seul : transactions refusées (403)", d($r));
    $r = send($router, 'GET', '/finances/export-bus.csv');
    assertTest($r['error'] === 'ForbiddenException', "stats.view_operations seul : export CSV refusé (403)", d($r));

    loginAs($adminA);
    $r = send($router, 'POST', '/finances/transactions', ['category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '10', 'transaction_date' => $today], false);
    assertTest($r['error'] === 'HttpException', "CSRF : POST sans jeton refusé", d($r));

    // ------------------------------------------------------------- [3] CRUD transaction via l'écran
    echo "\n[3/9] CRUD des transactions manuelles via les écrans...\n";

    loginAs($adminA);
    $before = $ovToday();
    $r = send($router, 'POST', '/finances/transactions', [
        'category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '4321.50',
        'transaction_date' => $today, 'description' => 'TEST-CRUD-1', 'reference' => 'REF-1', 'bus_id' => (string) $bus1,
    ]);
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/finances/transactions', "Création : redirection vers la liste", d($r));
    $created = Database::selectOne('SELECT * FROM transactions WHERE company_id = ? AND reference = ? LIMIT 1', [$tA->id(), 'REF-1']) ?? [];
    $crudId  = (int) ($created['id'] ?? 0);
    assertTest($crudId > 0 && ($created['type'] ?? null) === 'expense' && (int) ($created['bus_id'] ?? 0) === $bus1, "Création : type hérité de la catégorie, bus enregistré");
    assertTest(feq((float) ($ovToday()['expense'] ?? 0), (float) $before['expense'] + 4321.50), "Création : les dépenses du jour augmentent du montant saisi");
    assertTest(audit('finance.transaction_created', $crudId), "Audit finance.transaction_created enregistré");

    $r = send($router, 'GET', '/finances/transactions', [], true, ['q' => 'TEST-CRUD-1', 'date_from' => $today, 'date_to' => $today]);
    assertHtml($r, 'TEST-CRUD-1', "Liste : la transaction créée est retrouvée");
    assertHtml($r, 'REF-1', "Liste : la référence est affichée");

    $r = send($router, 'GET', "/finances/transactions/{$crudId}/modifier");
    assertTest($r['status'] === 200, "Édition : formulaire accessible", d($r));
    assertHtml($r, '4321.50', "Édition : le montant actuel est pré-rempli");

    $r = send($router, 'PUT', "/finances/transactions/{$crudId}", [
        'category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '5555.25',
        'transaction_date' => $today, 'description' => 'TEST-CRUD-1B', 'reference' => 'REF-1', 'bus_id' => (string) $bus1,
    ]);
    assertTest($r['status'] === 302, "Modification : redirection", d($r));
    assertTest(feq((float) (row('transactions', $crudId)['amount'] ?? 0), 5555.25), "Modification : nouveau montant en base");
    assertTest(feq((float) $ovToday()['expense'], (float) $before['expense'] + 5555.25), "Modification : aucun double comptage dans les KPIs");
    $nRef = (int) Database::selectOne('SELECT COUNT(*) AS n FROM transactions WHERE company_id = ? AND reference = ? AND deleted_at IS NULL', [$tA->id(), 'REF-1'])['n'];
    assertTest($nRef === 1, "Modification : une seule ligne pour la référence");

    $r = send($router, 'POST', '/finances/transactions', ['category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '0', 'transaction_date' => $today]);
    assertTest($r['status'] === 422, "Validation : montant nul refusé (422)", d($r));
    assertHtml($r, 'supérieur ou égal à 0.01', "Validation : message sur le montant");
    $r = send($router, 'POST', '/finances/transactions', ['payment_method_id' => $paymentId, 'amount' => '10', 'transaction_date' => $today]);
    assertTest($r['status'] === 422, "Validation : catégorie obligatoire (422)", d($r));
    assertHtml($r, 'obligatoire', "Validation : message « obligatoire »");

    $r = send($router, 'DELETE', "/finances/transactions/{$crudId}", ['confirm' => '1']);
    assertTest($r['status'] === 302, "Suppression : redirection", d($r));
    assertTest((row('transactions', $crudId)['deleted_at'] ?? null) !== null, "Suppression : logique uniquement (deleted_at renseigné)");
    assertTest(feq((float) $ovToday()['expense'], (float) $before['expense']), "Suppression : les KPIs reviennent à l'état initial");

    // ------------------------------------------------------------- [4] Transaction automatique : carburant
    echo "\n[4/9] Protection des transactions automatiques (plein)...\n";

    $fuelA = new FuelLogRepository($tA);
    $beforeFuel = $ovToday();
    $fuelId = $fuelA->record([
        'bus_id' => $bus1, 'filled_at' => $fuelA->toUtc("{$today} 08:00"),
        'liters' => '50', 'unit_price' => '29.00', 'mileage_km' => 5100, 'station' => 'TEST Station',
    ], $adminA);
    $fuelRow = $fuelA->findOrFail($fuelId);
    $txFuelId = (int) ($fuelRow['transaction_id'] ?? 0);
    assertTest($txFuelId > 0, "Plein : transaction liée créée");
    $txFuel = row('transactions', $txFuelId);
    assertTest(($txFuel['type'] ?? null) === 'expense' && feq((float) ($txFuel['amount'] ?? 0), 1450.0) && (int) ($txFuel['category_id'] ?? 0) === $catFuel, "Plein : transaction Carburant de 1 450,00 DZD");
    assertTest(feq((float) $ovToday()['expense'], (float) $beforeFuel['expense'] + 1450.0), "Plein : dépense comptée une seule fois");

    $r = send($router, 'GET', "/finances/transactions/{$txFuelId}/modifier");
    assertTest($r['status'] === 302, "Auto : l'écran d'édition directe est refusé (redirection)", d($r));
    assertFlash('automatique', "Auto : message invitant à modifier le plein d'origine");

    $r = send($router, 'PUT', "/finances/transactions/{$txFuelId}", ['category_id' => $catFuel, 'payment_method_id' => $paymentId, 'amount' => '9999', 'transaction_date' => $today]);
    assertTest($r['status'] === 302, "Auto : modification directe refusée (redirection)", d($r));
    assertFlash('automatique', "Auto : la modification directe est explicitement refusée");
    assertTest(feq((float) (row('transactions', $txFuelId)['amount'] ?? 0), 1450.0), "Auto : montant inchangé après la tentative");

    $r = send($router, 'DELETE', "/finances/transactions/{$txFuelId}", ['confirm' => '1']);
    assertTest($r['status'] === 302, "Auto : suppression directe refusée (redirection)", d($r));
    assertTest((row('transactions', $txFuelId)['deleted_at'] ?? null) === null, "Auto : la transaction n'est pas supprimée");

    // Modification du plein à la source (écran Carburant) : la transaction suit, sans doublon.
    $r = send($router, 'PUT', "/carburant/{$fuelId}", [
        'filled_at' => "{$today}T09:00", 'liters' => '50', 'unit_price' => '', 'total_amount' => '2000',
        'mileage_km' => '5200', 'station' => 'TEST Station',
    ]);
    assertTest($r['status'] === 302, "Plein modifié via l'écran Carburant", d($r));
    assertTest(feq((float) (row('transactions', $txFuelId)['amount'] ?? 0), 2000.0), "Plein modifié : la transaction liée passe à 2 000,00 DZD");
    $nFuel = (int) Database::selectOne('SELECT COUNT(*) AS n FROM transactions WHERE company_id = ? AND category_id = ? AND bus_id = ? AND transaction_date = ? AND deleted_at IS NULL', [$tA->id(), $catFuel, $bus1, $today])['n'];
    assertTest($nFuel === 1, "Plein modifié : toujours une seule transaction carburant pour le bus");
    assertTest(feq((float) $ovToday()['expense'], (float) $beforeFuel['expense'] + 2000.0), "Plein modifié : aucun double comptage dans les KPIs");

    // ------------------------------------------------------------- [5] Transaction automatique : maintenance
    echo "\n[5/9] Protection des transactions automatiques (maintenance)...\n";

    // Cycle réel : planification (aucune transaction), correction du coût avant achèvement,
    // puis complétion -> une seule transaction du montant final. (Une maintenance terminée
    // n'est plus modifiable : le dépôt le refuse, la correction se fait avant la complétion.)
    $mtA = new MaintenanceRepository($tA);
    $beforeMaint = $ovToday();
    $maintId = $mtA->schedule([
        'bus_id' => $bus1, 'maintenance_type' => 'corrective',
        'starts_at' => $mtA->toUtc("{$today} 09:00"), 'ends_at' => $mtA->toUtc("{$today} 11:00"),
        'cost' => '2500', 'description' => 'TEST Freins',
    ], $adminA);
    assertTest(($mtA->findOrFail($maintId)['transaction_id'] ?? null) === null, "Maintenance planifiée : aucune transaction créée");
    assertTest(feq((float) $ovToday()['expense'], (float) $beforeMaint['expense']), "Maintenance planifiée : aucun impact sur les KPIs");

    $mtA->update($maintId, ['cost' => '3000'], $adminA);
    $mtA->complete($maintId, ['ends_at' => $mtA->toUtc("{$today} 11:00"), 'cost' => '3000'], $adminA);
    $maintRow = $mtA->findOrFail($maintId);
    $txMaintId = (int) ($maintRow['transaction_id'] ?? 0);
    assertTest($txMaintId > 0, "Maintenance terminée : transaction liée créée");
    assertTest(feq((float) (row('transactions', $txMaintId)['amount'] ?? 0), 3000.0) && (int) (row('transactions', $txMaintId)['category_id'] ?? 0) === $catMaint, "Maintenance : transaction Entretien & Réparations du coût final (3 000,00 DZD)");
    assertTest(feq((float) $ovToday()['expense'], (float) $beforeMaint['expense'] + 3000.0), "Maintenance : dépense comptée une seule fois, aucun double comptage");

    $r = send($router, 'GET', "/finances/transactions/{$txMaintId}/modifier");
    assertTest($r['status'] === 302, "Auto (maintenance) : édition directe refusée", d($r));
    assertFlash('automatique', "Auto (maintenance) : message explicite");

    // ------------------------------------------------------------- [6] Catégories
    echo "\n[6/9] Catégories : création, verrous système, suppression...\n";

    loginAs($adminA);
    $r = send($router, 'POST', '/finances/categories', ['name' => 'TEST-CAT-1', 'type' => 'expense']);
    assertTest($r['status'] === 302, "Catégorie : création redirige vers la liste", d($r));
    $catRow = Database::selectOne('SELECT * FROM transaction_categories WHERE company_id = ? AND name = ? LIMIT 1', [$tA->id(), 'TEST-CAT-1']) ?? [];
    $cat1Id = (int) ($catRow['id'] ?? 0);
    assertTest($cat1Id > 0 && (int) ($catRow['is_system'] ?? 1) === 0, "Catégorie créée : libre (is_system = 0)");

    $r = send($router, 'POST', '/finances/categories', ['name' => 'TEST-CAT-1', 'type' => 'expense']);
    assertTest($r['status'] === 302, "Catégorie : doublon refusé (redirection)", d($r));
    assertFlash('existe déjà', "Catégorie : message de doublon");

    $r = send($router, 'POST', '/finances/categories', ['name' => 'TEST-CAT-X', 'type' => 'bogus']);
    assertTest($r['status'] === 302, "Catégorie : type invalide refusé (redirection)", d($r));
    assertFlash('non autorisée', "Catégorie : message de type invalide");

    $r = send($router, 'GET', "/finances/categories/{$catFuel}/modifier");
    assertTest($r['status'] === 302, "Système : écran d'édition refusé", d($r));
    assertFlash('système', "Système : message de verrouillage");

    $r = send($router, 'PUT', "/finances/categories/{$catFuel}", ['name' => 'Carburant modifié', 'type' => 'expense']);
    assertTest($r['status'] === 422, "Système : renommage refusé (422)", d($r));
    assertHtml($r, 'système', "Système : message de verrouillage sur le formulaire");
    assertTest((row('transaction_categories', $catFuel)['name'] ?? null) === 'Carburant', "Système : nom inchangé en base");

    $r = send($router, 'DELETE', "/finances/categories/{$catFuel}", ['confirm' => '1']);
    assertTest($r['status'] === 302, "Système : suppression refusée (redirection)", d($r));
    assertFlash('système', "Système : message de suppression refusée");
    assertTest((row('transaction_categories', $catFuel)['deleted_at'] ?? null) === null, "Système : la catégorie est toujours là");

    $r = send($router, 'PUT', "/finances/categories/{$catExpense}", ['name' => 'Fournitures bureau', 'type' => 'income']);
    assertTest($r['status'] === 422, "Catégorie utilisée : changement de type refusé (422)", d($r));
    assertHtml($r, 'ne peut pas changer', "Catégorie utilisée : explication du refus");

    $r = send($router, 'DELETE', "/finances/categories/{$catExpense}", ['confirm' => '1']);
    assertTest($r['status'] === 302, "Catégorie utilisée : suppression refusée (redirection)", d($r));
    assertFlash('utilisée', "Catégorie utilisée : message explicite");

    $r = send($router, 'PUT', "/finances/categories/{$cat1Id}", ['name' => 'TEST-CAT-1B', 'type' => 'expense']);
    assertTest($r['status'] === 302 && (row('transaction_categories', $cat1Id)['name'] ?? null) === 'TEST-CAT-1B', "Catégorie libre : renommage accepté");

    $r = send($router, 'POST', '/finances/categories', ['name' => 'TEST-CAT-DEL', 'type' => 'income']);
    $catDel = Database::selectOne('SELECT id FROM transaction_categories WHERE company_id = ? AND name = ? LIMIT 1', [$tA->id(), 'TEST-CAT-DEL']) ?? [];
    $r = send($router, 'DELETE', '/finances/categories/' . (int) ($catDel['id'] ?? 0), ['confirm' => '1']);
    assertTest($r['status'] === 302 && (row('transaction_categories', (int) ($catDel['id'] ?? 0))['deleted_at'] ?? null) !== null, "Catégorie libre inutilisée : suppression logique acceptée");

    // ------------------------------------------------------------- [7] Isolation entre entreprises
    echo "\n[7/9] Isolation multi-entreprise (404, jamais de fuite)...\n";

    loginAs($adminB);
    $r = send($router, 'GET', "/finances/transactions/{$expenseId}/modifier");
    assertTest($r['error'] === 'NotFoundException', "B : édition d'une transaction de A -> 404", d($r));
    $r = send($router, 'PUT', "/finances/transactions/{$expenseId}", ['category_id' => $catExpense, 'payment_method_id' => $paymentId, 'amount' => '1', 'transaction_date' => $today]);
    assertTest($r['error'] === 'NotFoundException', "B : modification d'une transaction de A -> 404", d($r));
    $r = send($router, 'DELETE', "/finances/transactions/{$expenseId}", ['confirm' => '1']);
    assertTest($r['error'] === 'NotFoundException', "B : suppression d'une transaction de A -> 404", d($r));
    assertTest(feq((float) (row('transactions', $expenseId)['amount'] ?? 0), 23456.0) && (row('transactions', $expenseId)['deleted_at'] ?? null) === null, "B : la transaction de A est intacte");

    $r = send($router, 'GET', "/finances/categories/{$catExpense}/modifier");
    assertTest($r['error'] === 'NotFoundException', "B : édition d'une catégorie de A -> 404", d($r));
    $r = send($router, 'PUT', "/finances/categories/{$catExpense}", ['name' => 'Piraté', 'type' => 'expense']);
    assertTest($r['error'] === 'NotFoundException', "B : modification d'une catégorie de A -> 404", d($r));
    $r = send($router, 'DELETE', "/finances/categories/{$catExpense}", ['confirm' => '1']);
    assertTest($r['error'] === 'NotFoundException', "B : suppression d'une catégorie de A -> 404", d($r));

    $catsB = new TransactionCategoryRepository($tB);
    $catB  = $catsB->create(['name' => 'TEST-CAT-B', 'type' => 'expense']);
    $r = send($router, 'POST', '/finances/transactions', ['category_id' => $catB, 'payment_method_id' => $paymentId, 'amount' => '10', 'transaction_date' => $today, 'bus_id' => (string) $bus1]);
    assertTest($r['error'] === 'NotFoundException', "B : transaction sur le bus de A -> 404", d($r));

    $r = send($router, 'GET', '/finances', [], true, ['date_from' => $today, 'date_to' => $today]);
    assertTest($r['status'] === 200 && !str_contains($r['html'], '123 456,00'), "B : le tableau de bord ne montre pas les chiffres de A", d($r));

    $r = send($router, 'POST', '/finances/categories', ['name' => 'TEST-CAT-1B', 'type' => 'expense']);
    assertTest($r['status'] === 302, "B : même nom de catégorie que A accepté (isolation par entreprise)", d($r));

    // ------------------------------------------------------------- [8] Exports CSV
    echo "\n[8/9] Exports CSV : en-têtes, contenu, anti-injection...\n";

    // Recette affectée à la ligne L7-R1 pour un bilan par ligne non nul et identifiable.
    $txA->create(['category_id' => $catIncome, 'payment_method_id' => $paymentId, 'amount' => '9999.00', 'transaction_date' => $today, 'description' => 'TEST-ROUTE-1', 'route_id' => $route1], $adminA);

    loginAs($adminA);
    $r = send($router, 'GET', '/finances/export-bus.csv', [], true, ['date_from' => $today, 'date_to' => $today]);
    assertTest($r['status'] === 200, "CSV bus : statut 200", d($r));
    assertTest(str_contains($r['headers']['Content-Type'] ?? '', 'text/csv'), "CSV bus : Content-Type text/csv", $r['headers']['Content-Type'] ?? 'absent');
    assertTest(str_contains($r['headers']['Content-Disposition'] ?? '', 'attachment; filename="bilan-bus_' . $today . '_' . $today . '.csv"'), "CSV bus : Content-Disposition attachment avec la période", $r['headers']['Content-Disposition'] ?? 'absent');
    assertTest(($r['headers']['X-Content-Type-Options'] ?? null) === 'nosniff', "CSV bus : X-Content-Type-Options nosniff");
    assertTest(str_starts_with($r['html'], "\xEF\xBB\xBF"), "CSV bus : BOM UTF-8 en tête de fichier");
    assertTest(str_contains($r['html'], 'Plaque') && str_contains($r['html'], 'Résultat net (DZD)'), "CSV bus : ligne d'en-têtes");

    $busRows   = $finA->byBus($today, $today);
    $bus1Bilan = null;
    $bus2Line  = '';
    foreach ($busRows as $b) {
        if ((int) $b['bus_id'] === $bus1) {
            $bus1Bilan = $b;
        }
    }
    foreach (explode("\n", $r['html']) as $line) {
        if (str_contains($line, 'L7-CRUD-2')) {
            $bus2Line = $line;
        }
    }
    assertTest($bus1Bilan !== null && str_contains($r['html'], number_format((float) $bus1Bilan['net'], 2, ',', '')), "CSV bus : résultat net identique à FinanceRepository (même source que l'écran)");
    assertTest($bus2Line !== '', "CSV bus : le bus sans activité est présent");
    assertTest($bus2Line !== '' && !str_contains($bus2Line, '—') && str_contains($bus2Line, ';;'), "CSV bus : cellules indéfinies vides (ni « — », ni division par zéro)");
    assertTest(str_contains($r['html'], "'=2+5+cmd"), "CSV bus : n° de parc commençant par « = » neutralisé (anti-injection)");

    $r = send($router, 'GET', '/finances/export-lignes.csv', [], true, ['date_from' => $today, 'date_to' => $today]);
    assertTest($r['status'] === 200, "CSV lignes : statut 200", d($r));
    assertTest(str_contains($r['headers']['Content-Disposition'] ?? '', 'attachment; filename="bilan-lignes_'), "CSV lignes : Content-Disposition attachment", $r['headers']['Content-Disposition'] ?? 'absent');
    assertTest(str_starts_with($r['html'], "\xEF\xBB\xBF"), "CSV lignes : BOM UTF-8");
    assertTest(str_contains($r['html'], "'=2+5+cmd"), "CSV lignes : nom de ligne commençant par « = » neutralisé (anti-injection)");
    assertTest(str_contains($r['html'], 'L7-R1') && str_contains($r['html'], '9999,00'), "CSV lignes : recettes de la ligne L7-R1 présentes (9999,00)");

    loginAs($viewerA);
    $r = send($router, 'GET', '/finances/export-bus.csv', [], true, ['date_from' => $today, 'date_to' => $today]);
    assertTest($r['status'] === 200, "CSV bus : la lecture seule finances.view peut exporter", d($r));

    // ------------------------------------------------------------- [9/9] Accès direct depuis /dashboard
    echo "\n[9/9] Accès direct aux Finances depuis le tableau de bord général...\n";

    loginAs($adminA);
    $r = send($router, 'GET', '/dashboard');
    assertTest($r['status'] === 200, "Admin : /dashboard accessible", d($r));
    assertHtml($r, 'href="/finances"', "Bloc Finances : lien direct vers le tableau de bord financier");
    $monthStart     = (new DateTimeImmutable($today))->modify('first day of this month')->format('Y-m-d');
    $expectedIncome = number_format((float) $finA->overview($monthStart, $today)['income'], 2, ',', ' ') . ' DZD';
    assertHtml($r, $expectedIncome, "Bloc Finances : recettes du mois en cours affichées sur /dashboard");
    assertHtml($r, 'href="/finances/transactions"', "Bloc Finances : lien vers les transactions (finances.view)");

    loginAs($viewerA);
    $r = send($router, 'GET', '/dashboard');
    assertTest($r['status'] === 200 && str_contains($r['html'], 'href="/finances"') && !str_contains($r['html'], 'finances/transactions/nouvelle'), "Lecture seule : lien Finances présent, création masquée", d($r));

    loginAs($opsA);
    $r = send($router, 'GET', '/dashboard');
    assertTest($r['status'] === 200 && !str_contains($r['html'], 'href="/finances"') && !str_contains($r['html'], '123 456,00'), "Sans droit financier : ni lien ni chiffres Finances sur /dashboard", d($r));

    // ------------------------------------------------------------- bilan
    echo "\n=== Bilan : {$testsPassed} réussis, {$testsFailed} échoué(s) ===\n";
    if ($testsFailed === 0) {
        echo "Couche écrans Finances (Partie 2) : 100% VALIDÉE\n";
    }
    exit($testsFailed > 0 ? 1 : 0);
} catch (Throwable $e) {
    echo "\n[ERREUR FATALE] " . (new ReflectionClass($e))->getShortName() . " : {$e->getMessage()}\n";
    exit(2);
}
