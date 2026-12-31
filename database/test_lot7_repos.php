<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 7 - Partie 1 : finances (recettes / dépenses), liaison automatique avec fuel_logs et
 * maintenance_records, et requêtes KPIs de rentabilité (DZD).
 * Couvre : CRUD + isolation company_id (catégories, transactions) ; création / modification /
 * suppression logique d'un plein et d'une maintenance avec vérification anti-doublon dans
 * transactions ; KPIs par bus et par ligne (y compris sans km / sans transactions) ; répartition
 * par catégorie ; série mensuelle ; non-régression rapide du Lot 6 (blocage 51012, conso, incidents).
 * Crée des entreprises de test (RC-L7-xxxxx).
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_repos.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use App\Repositories\BusRepository;
use App\Repositories\DepartureRepository;
use App\Repositories\DriverRepository;
use App\Repositories\FinanceRepository;
use App\Repositories\FuelLogRepository;
use App\Repositories\IncidentRepository;
use App\Repositories\InsurancePolicyRepository;
use App\Repositories\MaintenanceRepository;
use App\Repositories\RouteRepository;
use App\Repositories\StopRepository;
use App\Repositories\TechnicalInspectionRepository;
use App\Repositories\TransactionCategoryRepository;
use App\Repositories\TransactionRepository;
use App\Services\DepartureService;
use App\Services\FinanceSyncService;

echo "=== Tests Lot 7 - Partie 1 (finances, liaison automatique, KPIs DZD) ===\n\n";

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

/** Exécute $fn ; renvoie la BusinessRuleException levée (ScheduleConflictException comprise) ou null. */
function rule(callable $fn): ?BusinessRuleException
{
    try {
        $fn();
    } catch (BusinessRuleException $e) {
        return $e;
    }
    return null;
}

function code(?BusinessRuleException $e): string
{
    return $e === null ? 'AUCUNE EXCEPTION' : $e->ruleCode();
}

function throws(callable $fn, string $class): bool
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e instanceof $class;
    }
    return false;
}

/** Comparaison de montants / taux arrondis (tolérance 1 centime). */
function feq(float $a, float $b): bool
{
    return abs($a - $b) < 0.01;
}

function makeCompany(string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot7 {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L7-{$uniq}", "l7_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function addUser(Tenant $t, string $label): int
{
    $uniq = (string) random_int(100000, 999999);
    return Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (?, 'company', ?, ?, 'Test', ?, 'active')",
        [$t->id(), "l7_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), ucfirst($label)]
    );
}

function addBus(Tenant $t, string $plate, int $mileage = 0, string $status = 'active'): int
{
    return (new BusRepository($t))->insert([
        'plate_number' => $plate, 'brand' => 'Mercedes', 'model' => 'Travego', 'seats' => 50,
        'fuel_type' => 'diesel', 'mileage_km' => $mileage, 'status' => $status,
    ]);
}

function addDriver(Tenant $t, string $license): int
{
    return (new DriverRepository($t))->insert([
        'first_name' => 'Chauffeur', 'last_name' => $license, 'license_number' => $license,
        'license_expires_on' => '2040-01-01', 'status' => 'active',
    ]);
}

/** Ligne active de 2 arrêts pour pouvoir créer des départs. */
function network(Tenant $t, string $code = 'LN'): int
{
    $stops  = new StopRepository($t);
    $routes = new RouteRepository($t);
    $s1 = $stops->insert(['name' => 'Gare A ' . $code, 'city' => 'Sétif']);
    $s2 = $stops->insert(['name' => 'Gare B ' . $code, 'city' => 'Alger']);
    $id = $routes->create(['code' => $code, 'name' => 'Ligne ' . $code, 'distance_km' => 300, 'duration_min' => 240]);
    $routes->replaceStops($id, [
        ['stop_id' => $s1, 'offset_minutes' => 0,   'distance_from_start_km' => 0],
        ['stop_id' => $s2, 'offset_minutes' => 240, 'distance_from_start_km' => 300],
    ]);
    $routes->update($id, ['status' => 'active']);
    return $id;
}

/** Reproduit la création des 8 catégories système à l'activation (AdminController). */
function seedCategories(Tenant $t): void
{
    $defaults = [
        ['income', 'Billetterie'], ['income', 'Location / Affrètement'], ['income', 'Autres recettes'],
        ['expense', 'Carburant'], ['expense', 'Entretien & Réparations'], ['expense', 'Salaires & Primes'],
        ['expense', 'Péages & Taxes'], ['expense', 'Assurance & Contrôle technique'],
    ];
    foreach ($defaults as [$type, $name]) {
        Database::execute(
            'INSERT IGNORE INTO transaction_categories (company_id, name, type, is_system) VALUES (?, ?, ?, 1)',
            [$t->id(), $name, $type]
        );
    }
}

function row(string $table, int $id): array
{
    return Database::selectOne("SELECT * FROM {$table} WHERE id = ?", [$id]) ?? [];
}

/** Nombre de transactions ACTIVES portant cette référence pour l'entreprise. */
function activeTxByReference(Tenant $t, string $reference): int
{
    return (int) (Database::selectOne(
        'SELECT COUNT(*) AS n FROM transactions WHERE company_id = ? AND reference = ? AND deleted_at IS NULL',
        [$t->id(), $reference]
    )['n'] ?? 0);
}

function paymentMethodId(string $code): int
{
    return (int) (Database::selectOne('SELECT id FROM payment_methods WHERE code = ? LIMIT 1', [$code])['id'] ?? 0);
}

try {
    // Prérequis : les moyens de paiement de référence (cf. seed_reference.sql / lot7_setup.php).
    Database::execute("INSERT IGNORE INTO payment_methods (code, name) VALUES ('cash', 'Espèces'), ('other', 'Autre')");
    $cashId  = paymentMethodId('cash');
    $otherId = paymentMethodId('other');
    assertTest($cashId > 0 && $otherId > 0, "Moyens de paiement « cash » et « other » disponibles");

    $tA = makeCompany('A');
    $tB = makeCompany('B');
    $uA = addUser($tA, 'admin');
    $uB = addUser($tB, 'admin');
    seedCategories($tA);
    seedCategories($tB);

    $tz    = new DateTimeZone('Africa/Algiers');
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $day   = static fn (int $n): string => (new DateTimeImmutable($today))->modify(sprintf('%+d days', $n))->format('Y-m-d');

    $catA  = new TransactionCategoryRepository($tA);
    $catB  = new TransactionCategoryRepository($tB);
    $txA   = new TransactionRepository($tA);
    $txB   = new TransactionRepository($tB);
    $mtA   = new MaintenanceRepository($tA);
    $fuelA = new FuelLogRepository($tA);
    $syncA = new FinanceSyncService($tA);

    $billetId    = (int) $catA->findByNameAndType('Billetterie', 'income')['id'];
    $carburantId = (int) $catA->findByNameAndType('Carburant', 'expense')['id'];
    $entretienId = (int) $catA->findByNameAndType('Entretien & Réparations', 'expense')['id'];

    // ------------------------------------------------------------------ 1. Catégories : CRUD + isolation
    echo "[1/7] Catégories financières : CRUD, protections, isolation...\n";

    $custom = $catA->create(['name' => 'Péages locaux', 'type' => 'expense']);
    $crow   = $catA->findOrFail($custom);
    assertTest($custom > 0 && (int) $crow['is_system'] === 0 && $crow['type'] === 'expense', "Catégorie libre créée (non système)");

    $e = rule(fn () => $catA->create(['name' => 'Péages locaux', 'type' => 'expense']));
    assertTest(code($e) === 'FINANCE_CATEGORY_DUPLICATE', "Doublon nom + type refusé", code($e));
    $e = rule(fn () => $catA->create(['name' => 'Péages locaux', 'type' => 'income']));
    assertTest($e === null, "Même nom dans l'autre type : accepté");
    $customIncome = (int) $catA->findByNameAndType('Péages locaux', 'income')['id'];
    $e = rule(fn () => $catA->create(['name' => 'X', 'type' => 'zzz']));
    assertTest(code($e) === 'FINANCE_CATEGORY_INVALID', "Type invalide refusé", code($e));
    $e = rule(fn () => $catA->create(['name' => '  ', 'type' => 'expense']));
    assertTest(code($e) === 'FINANCE_CATEGORY_INVALID', "Nom vide refusé", code($e));
    $e = rule(fn () => $catA->create(['name' => str_repeat('a', 101), 'type' => 'expense']));
    assertTest(code($e) === 'FINANCE_CATEGORY_INVALID', "Nom de plus de 100 caractères refusé", code($e));

    $catA->update($custom, ['name' => 'Péages autoroute']);
    assertTest($catA->findOrFail($custom)['name'] === 'Péages autoroute', "Renommage d'une catégorie libre");
    $e = rule(fn () => $catA->update($custom, ['name' => 'Carburant']));
    assertTest(code($e) === 'FINANCE_CATEGORY_DUPLICATE', "Renommage vers un nom déjà pris (même type) refusé", code($e));

    $e = rule(fn () => $catA->update($billetId, ['name' => 'Billetterie voyageurs']));
    assertTest(code($e) === 'FINANCE_CATEGORY_SYSTEM_LOCKED', "Renommer une catégorie système refusé", code($e));
    $e = rule(fn () => $catA->update($billetId, ['type' => 'expense']));
    assertTest(code($e) === 'FINANCE_CATEGORY_SYSTEM_LOCKED', "Changer le type d'une catégorie système refusé", code($e));
    $e = rule(fn () => $catA->delete($billetId));
    assertTest(code($e) === 'FINANCE_CATEGORY_SYSTEM_LOCKED', "Supprimer une catégorie système refusée", code($e));
    assertTest($catA->update($billetId, ['name' => 'Billetterie']) >= 0, "Ré-enregistrer une catégorie système à l'identique : accepté");

    $free = $catA->create(['name' => 'Libre', 'type' => 'income']);
    $catA->update($free, ['type' => 'expense']);
    assertTest($catA->findOrFail($free)['type'] === 'expense', "Changement de type d'une catégorie jamais utilisée : accepté");
    assertTest($catA->delete($free) && $catA->find($free) === null, "Suppression logique d'une catégorie inutilisée");
    $freeAgain = $catA->create(['name' => 'Libre', 'type' => 'expense']);
    assertTest($freeAgain > 0, "Le nom est réutilisable après suppression logique");

    $r = $catA->search(['type' => 'expense', 'q' => 'Carburant']);
    assertTest($r['total'] === 1 && $r['items'][0]['name'] === 'Carburant', "search() : type + recherche par nom");
    $expenseCats = array_column($catA->allByType('expense'), 'name');
    assertTest(in_array('Carburant', $expenseCats, true) && in_array('Entretien & Réparations', $expenseCats, true), "allByType('expense') : catégories système présentes");

    assertTest($catB->find($custom) === null, "Isolation : B ne voit pas la catégorie libre de A");
    $customB = $catB->create(['name' => 'Péages autoroute', 'type' => 'expense']);
    assertTest($customB > 0, "Isolation : le même nom peut exister dans une autre entreprise");
    assertTest(throws(fn () => $catB->update($custom, ['name' => 'Piraté']), NotFoundException::class), "Isolation : B ne peut pas modifier la catégorie de A (404)");
    assertTest(throws(fn () => $catB->delete($custom), NotFoundException::class), "Isolation : B ne peut pas supprimer la catégorie de A (404)");

    // ------------------------------------------------------------------ 2. Transactions manuelles : CRUD + isolation
    echo "\n[2/7] Transactions manuelles : CRUD, validations, isolation...\n";

    $busA2  = addBus($tA, 'L7-A02');
    $routeA = network($tA, 'LA');
    $depA   = (new DepartureRepository($tA))->createOneOff($routeA, $day(5), '08:00');
    $busB2  = addBus($tB, 'L7-B02');
    $routeB = network($tB, 'LB');
    $depB   = (new DepartureRepository($tB))->createOneOff($routeB, $day(5), '08:00');

    $t1 = $txA->create([
        'category_id' => $billetId, 'payment_method_id' => $cashId, 'amount' => '50000',
        'transaction_date' => $day(-1), 'description' => 'Recettes de la ligne', 'reference' => 'REC-1',
        'bus_id' => $busA2, 'route_id' => $routeA, 'departure_id' => $depA,
    ], $uA);
    $tr1 = $txA->findOrFail($t1);
    assertTest(
        $tr1['type'] === 'income' && $tr1['amount'] === '50000.00' && (int) $tr1['created_by'] === $uA
        && (int) $tr1['bus_id'] === $busA2 && (int) $tr1['route_id'] === $routeA && (int) $tr1['departure_id'] === $depA,
        "Recette créée : type déduit de la catégorie, auteur et rattachements enregistrés"
    );

    $baseTx = ['category_id' => $billetId, 'payment_method_id' => $cashId, 'amount' => '100', 'transaction_date' => $day(-1)];
    foreach ([
        'montant nul'        => [array_merge($baseTx, ['amount' => '0']), 'FINANCE_INVALID'],
        'montant négatif'    => [array_merge($baseTx, ['amount' => '-5']), 'FINANCE_INVALID'],
        'montant non numérique' => [array_merge($baseTx, ['amount' => 'abc']), 'FINANCE_INVALID'],
        'catégorie absente'  => [array_merge($baseTx, ['category_id' => 0]), 'FINANCE_INVALID'],
        'date invalide'      => [array_merge($baseTx, ['transaction_date' => '32/01/2026']), 'FINANCE_INVALID'],
        'type ≠ catégorie'   => [array_merge($baseTx, ['type' => 'expense']), 'FINANCE_CATEGORY_TYPE_MISMATCH'],
        'moyen inconnu'      => [array_merge($baseTx, ['payment_method_id' => 999999999]), 'FINANCE_PAYMENT_METHOD_INVALID'],
    ] as $label => [$payload, $expected]) {
        $e = rule(fn () => $txA->create($payload, $uA));
        assertTest(code($e) === $expected, "Transaction refusée : {$label}", code($e));
    }
    assertTest(throws(fn () => $txA->create(array_merge($baseTx, ['category_id' => 999999999]), $uA), NotFoundException::class), "Catégorie d'une autre entreprise / inexistante : 404");
    assertTest(throws(fn () => $txA->create(array_merge($baseTx, ['bus_id' => $busB2]), $uA), NotFoundException::class), "Bus d'une autre entreprise : 404");
    assertTest(throws(fn () => $txA->create(array_merge($baseTx, ['route_id' => $routeB]), $uA), NotFoundException::class), "Ligne d'une autre entreprise : 404");
    assertTest(throws(fn () => $txA->create(array_merge($baseTx, ['departure_id' => $depB]), $uA), NotFoundException::class), "Départ d'une autre entreprise : 404");
    $e = rule(fn () => $txA->create($baseTx));
    assertTest(code($e) === 'FINANCE_ACTOR_REQUIRED', "Saisie manuelle sans auteur (ni paramètre, ni session) refusée", code($e));

    Database::execute("INSERT INTO payment_methods (code, name, is_active) VALUES ('l7_tmp', 'Temporaire', 0)");
    $tmpPaymentId = paymentMethodId('l7_tmp');
    $e = rule(fn () => $txA->create(array_merge($baseTx, ['payment_method_id' => $tmpPaymentId]), $uA));
    assertTest(code($e) === 'FINANCE_PAYMENT_METHOD_INACTIVE', "Moyen de paiement désactivé refusé", code($e));
    Database::execute('DELETE FROM payment_methods WHERE code = ?', ['l7_tmp']);

    $txA->update($t1, ['amount' => '55000', 'description' => 'Recettes corrigées']);
    $tr1 = $txA->findOrFail($t1);
    assertTest($tr1['amount'] === '55000.00' && $tr1['description'] === 'Recettes corrigées' && (int) $tr1['created_by'] === $uA, "Modification : montant et description, auteur d'origine conservé");
    $e = rule(fn () => $txA->update($t1, ['category_id' => $carburantId]));
    assertTest(code($e) === 'FINANCE_CATEGORY_TYPE_MISMATCH', "Bascule vers une catégorie de l'autre type sans changer le type : refusée", code($e));

    // Catégorie utilisée par une transaction : type figé et suppression refusée.
    $usedCat = $catA->create(['name' => 'Catégorie utilisée', 'type' => 'expense']);
    $txA->create(['category_id' => $usedCat, 'payment_method_id' => $cashId, 'amount' => '42', 'transaction_date' => $day(-1)], $uA);
    $e = rule(fn () => $catA->update($usedCat, ['type' => 'income']));
    assertTest(code($e) === 'FINANCE_CATEGORY_IN_USE', "Type d'une catégorie utilisée par des transactions : refusé", code($e));
    $e = rule(fn () => $catA->delete($usedCat));
    assertTest(code($e) === 'FINANCE_CATEGORY_IN_USE', "Suppression d'une catégorie utilisée refusée", code($e));

    $r = $txA->search(['type' => 'income', 'bus_id' => $busA2]);
    assertTest($r['total'] === 1 && $r['items'][0]['category_name'] === 'Billetterie' && $r['items'][0]['auto_source'] === null, "search() : type + bus, catégorie jointe, saisie manuelle");
    assertTest($txA->search(['q' => 'REC-1'])['total'] === 1, "search() : recherche par référence");
    assertTest($txA->search(['date_from' => $day(-1), 'date_to' => $day(-1), 'type' => 'income'])['total'] === 1, "search() : jour exact inclus");
    assertTest($txA->search(['date_from' => $day(10), 'type' => 'income'])['total'] === 0, "search() : période postérieure exclut la recette");

    $tDel = $txA->create(['category_id' => $carburantId, 'payment_method_id' => $cashId, 'amount' => '10', 'transaction_date' => $day(-1)], $uA);
    assertTest($txA->delete($tDel, $uA) && $txA->find($tDel) === null && row('transactions', $tDel)['deleted_at'] !== null, "Suppression logique d'une transaction manuelle");

    assertTest($txB->find($t1) === null, "Isolation : B ne voit pas la transaction de A");
    assertTest($txB->search(['q' => 'REC-1'])['total'] === 0, "Isolation : la recherche de B ne fuite pas");
    assertTest(throws(fn () => $txB->update($t1, ['amount' => '1']), NotFoundException::class), "Isolation : B ne peut pas modifier la transaction de A (404)");
    assertTest(throws(fn () => $txB->delete($t1), NotFoundException::class), "Isolation : B ne peut pas supprimer la transaction de A (404)");

    // ------------------------------------------------------------------ 3. Liaison automatique : carburant
    echo "\n[3/7] Liaison automatique carburant <-> transactions (anti-doublon)...\n";

    $busF  = addBus($tA, 'L7-F01', 10000);
    $drvF  = addDriver($tA, 'L7-DF1');
    $f1 = $fuelA->record([
        'bus_id' => $busF, 'driver_id' => $drvF, 'filled_at' => $fuelA->toUtc("{$day(-2)} 10:00"),
        'liters' => '40', 'unit_price' => '29.00', 'mileage_km' => 10100, 'station' => 'Naftal Sétif',
        'created_by' => $uA,
    ]);
    $fr  = $fuelA->findOrFail($f1);
    $ftx = $fr['transaction_id'] !== null ? $txA->findOrFail((int) $fr['transaction_id']) : [];
    assertTest($fr['transaction_id'] !== null, "Plein créé : transaction_id lié (Lot 7)");
    assertTest(
        ($ftx['type'] ?? null) === 'expense' && ($ftx['amount'] ?? null) === '1160.00'
        && (int) ($ftx['category_id'] ?? 0) === $carburantId && (int) ($ftx['bus_id'] ?? 0) === $busF
        && empty($ftx['route_id']) && empty($ftx['departure_id'])
        && (int) ($ftx['payment_method_id'] ?? 0) === $cashId && (int) ($ftx['created_by'] ?? 0) === $uA,
        "Transaction générée : dépense Carburant du bus, espèces, auteur, sans ligne ni départ"
    );
    assertTest(($ftx['transaction_date'] ?? null) === $day(-2) && ($ftx['reference'] ?? null) === 'FUEL-' . $f1, "Transaction générée : date locale du plein, référence FUEL-{id}");
    assertTest(activeTxByReference($tA, 'FUEL-' . $f1) === 1, "Anti-doublon : exactement une transaction active pour le plein");

    $e = rule(fn () => $txA->update((int) $fr['transaction_id'], ['amount' => '1']));
    assertTest(code($e) === 'FINANCE_TRANSACTION_AUTO', "Transaction générée non modifiable directement", code($e));
    $e = rule(fn () => $txA->delete((int) $fr['transaction_id']));
    assertTest(code($e) === 'FINANCE_TRANSACTION_AUTO', "Transaction générée non supprimable directement", code($e));

    $linkedTxId = (int) $fr['transaction_id'];
    $fuelA->update($f1, ['liters' => '50', 'payment_method_id' => $otherId], $uA);
    $fr     = $fuelA->findOrFail($f1);
    $ftx    = $txA->findOrFail($linkedTxId);
    assertTest((int) $fr['transaction_id'] === $linkedTxId && $ftx['amount'] === '1450.00', "Modification du plein : même transaction, montant resynchronisé (50 x 29,00)");
    assertTest((int) $ftx['payment_method_id'] === $otherId, "Modification : moyen de paiement explicite appliqué à la transaction générée");
    assertTest(activeTxByReference($tA, 'FUEL-' . $f1) === 1, "Anti-doublon après modification : toujours une seule transaction");

    $fuelA->update($f1, ['unit_price' => '0'], $uA);
    assertTest($fuelA->findOrFail($f1)['transaction_id'] === null && $txA->find($linkedTxId) === null, "Plein à 0 DZD : liaison débranchée, transaction supprimée logiquement (amount > 0)");
    assertTest(activeTxByReference($tA, 'FUEL-' . $f1) === 0, "Plein à 0 DZD : plus aucune transaction active");

    $fuelA->update($f1, ['unit_price' => '29.00'], $uA);
    $fr = $fuelA->findOrFail($f1);
    assertTest($fr['transaction_id'] !== null && activeTxByReference($tA, 'FUEL-' . $f1) === 1, "Plein redevenu payant : une seule transaction active (restaurée, pas de doublon)");

    $fuelA->delete($f1, $uA);
    assertTest($fuelA->find($f1) === null, "Suppression du plein : suppression logique");
    assertTest(row('fuel_logs', $f1)['transaction_id'] === null && row('transactions', $linkedTxId)['deleted_at'] !== null, "Suppression du plein : liaison débranchée et transaction supprimée logiquement");
    assertTest(activeTxByReference($tA, 'FUEL-' . $f1) === 0, "Suppression du plein : aucune transaction active ne subsiste");

    // Sans auteur : liaison différée, puis rattrapage par backfill.
    $busF2 = addBus($tA, 'L7-F02', 5000);
    $f2 = $fuelA->record(['bus_id' => $busF2, 'filled_at' => $fuelA->toUtc("{$day(-1)} 10:00"), 'liters' => '20', 'unit_price' => '29', 'mileage_km' => 5100]);
    assertTest($fuelA->findOrFail($f2)['transaction_id'] === null && activeTxByReference($tA, 'FUEL-' . $f2) === 0, "Sans auteur (CLI) : plein enregistré, liaison différée (transaction_id NULL)");
    $syncA->backfill($uA);
    assertTest($fuelA->findOrFail($f2)['transaction_id'] !== null && activeTxByReference($tA, 'FUEL-' . $f2) === 1, "backfill() avec auteur : le plein est rattaché à sa transaction");
    $syncA->backfill($uA);
    assertTest(activeTxByReference($tA, 'FUEL-' . $f2) === 1, "backfill() relancé : toujours une seule transaction (idempotent)");

    // Auteur d'une autre entreprise : refus + rollback complet du plein.
    $beforeF2 = (int) (Database::selectOne('SELECT COUNT(*) AS n FROM fuel_logs WHERE company_id = ? AND bus_id = ?', [$tA->id(), $busF2])['n'] ?? 0);
    $e = rule(fn () => $fuelA->record(['bus_id' => $busF2, 'filled_at' => $fuelA->toUtc("{$day(-1)} 11:00"), 'liters' => '10', 'unit_price' => '29', 'mileage_km' => 5200, 'created_by' => $uB]));
    $afterF2 = (int) (Database::selectOne('SELECT COUNT(*) AS n FROM fuel_logs WHERE company_id = ? AND bus_id = ?', [$tA->id(), $busF2])['n'] ?? 0);
    assertTest(code($e) === 'FINANCE_ACTOR_INVALID' && $afterF2 === $beforeF2, "Auteur d'une autre entreprise : plein refusé et annulé (rollback), code=" . code($e));

    // Isolation de la synchro : B génère ses propres transactions.
    $busFB = addBus($tB, 'L7-FB1', 1000);
    $fuelB = new FuelLogRepository($tB);
    $fB = $fuelB->record(['bus_id' => $busFB, 'filled_at' => $fuelB->toUtc("{$day(-1)} 10:00"), 'liters' => '10', 'unit_price' => '30', 'mileage_km' => 1100, 'created_by' => $uB]);
    $fBr = $fuelB->findOrFail($fB);
    assertTest($fBr['transaction_id'] !== null && activeTxByReference($tB, 'FUEL-' . $fB) === 1, "Entreprise B : sa transaction générée existe chez B");
    assertTest($txA->find((int) $fBr['transaction_id']) === null && $fuelA->find($fB) === null, "Isolation : A ne voit ni le plein ni la transaction de B");

    // ------------------------------------------------------------------ 4. Liaison automatique : maintenance
    echo "\n[4/7] Liaison automatique maintenance <-> transactions...\n";

    $busM = addBus($tA, 'L7-M01', 5000);
    $mStart = $mtA->toUtc("{$day(3)} 09:00");
    $mEnd   = $mtA->toUtc("{$day(3)} 12:00");

    $m1 = $mtA->schedule(['bus_id' => $busM, 'maintenance_type' => 'corrective', 'starts_at' => $mStart, 'ends_at' => $mEnd, 'cost' => '4000', 'description' => 'Freins'], $uA);
    assertTest($mtA->findOrFail($m1)['transaction_id'] === null && activeTxByReference($tA, 'MAINT-' . $m1) === 0, "Maintenance planifiée : aucune transaction (dépense pas encore engagée)");

    $mtA->update($m1, ['cost' => '4500'], $uA);
    assertTest($mtA->findOrFail($m1)['transaction_id'] === null && activeTxByReference($tA, 'MAINT-' . $m1) === 0, "Maintenance modifiée (planifiée) : toujours aucune transaction");

    $mtA->start($m1);
    assertTest($mtA->findOrFail($m1)['transaction_id'] === null, "Maintenance démarrée : toujours aucune transaction");

    $mtA->complete($m1, ['ends_at' => $mEnd, 'cost' => '6000'], $uA);
    $mr      = $mtA->findOrFail($m1);
    $mtx     = $mr['transaction_id'] !== null ? $txA->findOrFail((int) $mr['transaction_id']) : [];
    assertTest($mr['status'] === 'done' && $mr['transaction_id'] !== null, "Maintenance terminée : transaction générée (statut done)");
    assertTest(
        ($mtx['type'] ?? null) === 'expense' && ($mtx['amount'] ?? null) === '6000.00'
        && (int) ($mtx['category_id'] ?? 0) === $entretienId && (int) ($mtx['bus_id'] ?? 0) === $busM
        && ($mtx['transaction_date'] ?? null) === $day(3) && ($mtx['reference'] ?? null) === 'MAINT-' . $m1
        && (int) ($mtx['created_by'] ?? 0) === $uA,
        "Transaction générée : dépense Entretien & Réparations du bus, datée de la fin, créée par l'auteur"
    );
    assertTest(activeTxByReference($tA, 'MAINT-' . $m1) === 1, "Anti-doublon maintenance : une seule transaction");
    $maintTxId = (int) $mr['transaction_id'];
    $e = rule(fn () => $txA->delete($maintTxId));
    assertTest(code($e) === 'FINANCE_TRANSACTION_AUTO', "Transaction de maintenance non supprimable directement", code($e));

    // Création directe « done » (historique) : transaction immédiate.
    $hist = $mtA->schedule(['bus_id' => $busM, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$day(-4)} 09:00"), 'ends_at' => $mtA->toUtc("{$day(-4)} 11:00"), 'cost' => '2500', 'status' => 'done'], $uA);
    assertTest($mtA->findOrFail($hist)['transaction_id'] !== null && activeTxByReference($tA, 'MAINT-' . $hist) === 1, "Maintenance historique « done » à la création : transaction immédiate");

    // Coût nul : rien à générer.
    $free0 = $mtA->schedule(['bus_id' => $busM, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$day(-4)} 12:00"), 'cost' => '0', 'status' => 'done'], $uA);
    assertTest($mtA->findOrFail($free0)['transaction_id'] === null && activeTxByReference($tA, 'MAINT-' . $free0) === 0, "Maintenance terminée à 0 DZD : aucune transaction (amount > 0)");

    // Préventive terminée sans kilométrage : refus existant (non-régression Lot 6).
    $e = rule(fn () => $mtA->schedule(['bus_id' => $busM, 'maintenance_type' => 'preventive', 'starts_at' => $mtA->toUtc("{$day(-4)} 13:00"), 'cost' => '100', 'status' => 'done'], $uA));
    assertTest(code($e) === 'MAINTENANCE_MILEAGE_REQUIRED', "Préventive terminée sans kilométrage : toujours refusée", code($e));

    // Annulation puis suppression : aucune transaction à aucun moment.
    $mCancel = $mtA->schedule(['bus_id' => $busM, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$day(6)} 09:00"), 'ends_at' => $mtA->toUtc("{$day(6)} 10:00"), 'cost' => '1000'], $uA);
    $mtA->cancel($mCancel, $uA);
    assertTest($mtA->findOrFail($mCancel)['status'] === 'cancelled' && $mtA->findOrFail($mCancel)['transaction_id'] === null && activeTxByReference($tA, 'MAINT-' . $mCancel) === 0, "Maintenance annulée : aucune transaction");
    assertTest($mtA->delete($mCancel, $uA) && $mtA->find($mCancel) === null && activeTxByReference($tA, 'MAINT-' . $mCancel) === 0, "Maintenance annulée supprimée : toujours aucune transaction");

    $mPlan = $mtA->schedule(['bus_id' => $busM, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$day(7)} 09:00"), 'cost' => '500'], $uA);
    assertTest($mtA->delete($mPlan, $uA) && $mtA->find($mPlan) === null, "Maintenance planifiée supprimée (suppression logique)");

    // Une maintenance terminée ne se supprime pas : sa dépense fait partie de l'historique.
    $e = rule(fn () => $mtA->delete($m1));
    assertTest(code($e) === 'MAINTENANCE_STATE' && activeTxByReference($tA, 'MAINT-' . $m1) === 1, "Maintenance terminée non supprimable : transaction conservée");

    // Sans auteur : différée puis rattrapée par backfill.
    $busM2 = addBus($tA, 'L7-M02', 100);
    $mNoActor = $mtA->schedule(['bus_id' => $busM2, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$day(-2)} 09:00"), 'cost' => '1800', 'status' => 'done']);
    assertTest($mtA->findOrFail($mNoActor)['transaction_id'] === null, "Maintenance « done » sans auteur : liaison différée");
    $syncA->backfill($uA);
    assertTest($mtA->findOrFail($mNoActor)['transaction_id'] !== null && activeTxByReference($tA, 'MAINT-' . $mNoActor) === 1, "backfill() : maintenance rattachée à sa transaction");

    // ------------------------------------------------------------------ 5. KPIs : vue d'ensemble, par bus, par ligne, par catégorie
    echo "\n[5/7] KPIs financiers (DZD) : overview, par bus, par ligne, par catégorie...\n";

    $tK  = makeCompany('KPI');
    $uK  = addUser($tK, 'admin');
    seedCategories($tK);
    $finK  = new FinanceRepository($tK);
    $catK  = new TransactionCategoryRepository($tK);
    $txK   = new TransactionRepository($tK);
    $mtK   = new MaintenanceRepository($tK);
    $fuelK = new FuelLogRepository($tK);

    $kb1 = addBus($tK, 'L7-K01', 9900);
    $kb2 = addBus($tK, 'L7-K02', 0);
    $kb3 = addBus($tK, 'L7-K03', 5000);
    $routeK1 = network($tK, 'LK1');
    $routeK2 = network($tK, 'LK2');
    addDriver($tK, 'L7-DK1');

    $mkDeparture = static function (string $date, string $status) use ($tK, $routeK1, $kb1, $mtK): int {
        $dep = $mtK->toUtc("{$date} 06:00");
        $arr = $mtK->toUtc("{$date} 10:00");
        return Database::insert(
            "INSERT INTO departures (company_id, route_id, bus_id, service_date, scheduled_departure_at, scheduled_arrival_at, actual_departure_at, actual_arrival_at, passengers_count, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 40, ?)",
            [$tK->id(), $routeK1, $kb1, $date, $dep, $arr, $dep, $arr, $status]
        );
    };
    $depK1 = $mkDeparture($day(-2), 'completed');
    $mkDeparture($day(-1), 'completed');
    $mkDeparture($day(-1), 'cancelled');

    $fuelK->record(['bus_id' => $kb1, 'filled_at' => $fuelK->toUtc("{$day(-10)} 10:00"), 'liters' => '30', 'unit_price' => '29.00', 'mileage_km' => 10000, 'created_by' => $uK]);
    $fuelK->record(['bus_id' => $kb1, 'filled_at' => $fuelK->toUtc("{$day(-1)} 10:00"), 'liters' => '40', 'unit_price' => '29.00', 'mileage_km' => 10500, 'created_by' => $uK]);
    $fuelK->record(['bus_id' => $kb3, 'filled_at' => $fuelK->toUtc("{$day(-5)} 10:00"), 'liters' => '25', 'unit_price' => '30.00', 'mileage_km' => 5100, 'created_by' => $uK]);

    $mk = $mtK->schedule(['bus_id' => $kb1, 'maintenance_type' => 'corrective', 'starts_at' => $mtK->toUtc("{$day(-3)} 09:00"), 'ends_at' => $mtK->toUtc("{$day(-3)} 12:00"), 'cost' => '1000'], $uK);
    $mtK->complete($mk, ['ends_at' => $mtK->toUtc("{$day(-3)} 12:00"), 'cost' => '5000'], $uK);

    $txK->create(['category_id' => (int) $catK->findByNameAndType('Billetterie', 'income')['id'], 'payment_method_id' => $cashId, 'amount' => '100000', 'transaction_date' => $day(-1), 'bus_id' => $kb1, 'route_id' => $routeK1, 'departure_id' => $depK1, 'description' => 'Billetterie LK1'], $uK);
    $txK->create(['category_id' => (int) $catK->findByNameAndType('Péages & Taxes', 'expense')['id'], 'payment_method_id' => $cashId, 'amount' => '2000', 'transaction_date' => $day(-1), 'bus_id' => $kb1, 'route_id' => $routeK1], $uK);
    $txK->create(['category_id' => (int) $catK->findByNameAndType('Salaires & Primes', 'expense')['id'], 'payment_method_id' => $cashId, 'amount' => '1000', 'transaction_date' => $day(-2), 'route_id' => $routeK1], $uK);
    $txK->create(['category_id' => (int) $catK->findByNameAndType('Autres recettes', 'income')['id'], 'payment_method_id' => $cashId, 'amount' => '7777', 'transaction_date' => $day(-60), 'bus_id' => $kb1], $uK);

    $fromP = $day(-30);
    $toP   = $day(0);

    $ov = $finK->overview($fromP, $toP);
    assertTest(feq($ov['income'], 100000) && feq($ov['expense'], 10780) && feq($ov['net'], 89220), "overview() période : recettes 100 000, dépenses 10 780, net 89 220", json_encode($ov));
    assertTest($ov['margin_pct'] !== null && feq($ov['margin_pct'], 89.22), "overview() : marge 89,22 %");
    assertTest($ov['income_count'] === 1 && $ov['expense_count'] === 6, "overview() : 1 recette, 6 dépenses (3 pleins, 1 maintenance, 2 manuelles)");
    assertTest($ov['km'] === 500 && $ov['cost_per_km'] !== null && feq($ov['cost_per_km'], 21.56), "overview() : 500 km suivis, coût/km 21,56 DZD");
    $ovAll = $finK->overview();
    assertTest(feq($ovAll['income'], 107777) && feq($ovAll['expense'], 10780), "overview() sans période : la recette hors période (J-60) est incluse");
    $e = rule(fn () => $finK->overview($day(0), $day(-30)));
    assertTest(code($e) === 'FINANCE_PERIOD_INVALID', "overview() : période inversée refusée", code($e));
    $e = rule(fn () => $finK->byBus('2026-13-01'));
    assertTest(code($e) === 'FINANCE_PERIOD_INVALID', "byBus() : date malformée refusée", code($e));

    $byBus = [];
    foreach ($finK->byBus($fromP, $toP) as $r) {
        $byBus[$r['plate_number']] = $r;
    }
    $k1 = $byBus['L7-K01'] ?? [];
    assertTest(
        isset($byBus['L7-K01'])
        && feq($k1['income'], 100000) && feq($k1['fuel'], 2030) && feq($k1['maintenance'], 5000)
        && feq($k1['other_expense'], 2000) && feq($k1['expenses'], 9030) && feq($k1['net'], 90970),
        "byBus K01 : recettes 100 000, carburant 2 030, maintenance 5 000, autres 2 000, net 90 970",
        json_encode($k1)
    );
    assertTest($k1['margin_pct'] !== null && feq($k1['margin_pct'], 90.97) && $k1['km'] === 500 && feq($k1['l_per_100km'], 8.0) && feq($k1['cost_per_km'], 18.06) && $k1['fuel_fills'] === 2, "byBus K01 : marge 90,97 %, 500 km, 8,00 L/100 km, 18,06 DZD/km");
    $k2 = $byBus['L7-K02'] ?? null;
    assertTest($k2 !== null && feq($k2['income'], 0) && feq($k2['expenses'], 0) && feq($k2['net'], 0), "byBus K02 (aucune activité) : zéros");
    assertTest($k2 !== null && $k2['margin_pct'] === null && $k2['km'] === null && $k2['l_per_100km'] === null && $k2['cost_per_km'] === null, "byBus K02 : marge, conso et coût/km indéfinis (null, pas de division par zéro)");
    $k3 = $byBus['L7-K03'] ?? null;
    assertTest($k3 !== null && feq($k3['fuel'], 750) && feq($k3['net'], -750) && $k3['margin_pct'] === null && $k3['km'] === null && $k3['cost_per_km'] === null && $k3['l_per_100km'] === null && $k3['fuel_fills'] === 1, "byBus K03 (un seul relevé) : carburant compté, km/conso/coût indéfinis");

    $byRoute = [];
    foreach ($finK->byRoute($fromP, $toP) as $r) {
        $byRoute[$r['code']] = $r;
    }
    $r1 = $byRoute['LK1'] ?? [];
    assertTest(($r1['departures'] ?? null) === 2, "byRoute LK1 : 2 départs (l'annulé est exclu)");
    assertTest(feq($r1['income'] ?? -1, 100000) && feq($r1['expenses'] ?? -1, 3000) && feq($r1['net'] ?? -1, 97000) && feq($r1['net_per_departure'] ?? -1, 48500), "byRoute LK1 : recettes 100 000, dépenses affectées 3 000, net/départ 48 500", json_encode($r1));
    $r2 = $byRoute['LK2'] ?? null;
    assertTest($r2 !== null && $r2['departures'] === 0 && feq($r2['net'], 0) && $r2['margin_pct'] === null && $r2['net_per_departure'] === null, "byRoute LK2 (aucun départ) : moyenne par départ indéfinie");

    $expByCat = [];
    $expensesByCatTotal = 0.0;
    foreach ($finK->byCategory($fromP, $toP, 'expense') as $r) {
        $expByCat[$r['name']] = $r;
        $expensesByCatTotal += $r['amount'];
    }
    assertTest(feq($expByCat['Carburant']['amount'] ?? -1, 2780) && feq($expByCat['Entretien & Réparations']['amount'] ?? -1, 5000) && feq($expByCat['Péages & Taxes']['amount'] ?? -1, 2000) && feq($expByCat['Salaires & Primes']['amount'] ?? -1, 1000), "byCategory dépenses : Carburant 2 780, Entretien 5 000, Péages 2 000, Salaires 1 000");
    assertTest(feq($expByCat['Carburant']['share_pct'] ?? -1, 25.79) && feq($expByCat['Entretien & Réparations']['share_pct'] ?? -1, 46.38), "byCategory : parts 25,79 % et 46,38 %");
    assertTest(feq($expensesByCatTotal, $ov['expense']), "Cohérence : total par catégorie = dépenses de l'overview");
    $incByCat = $finK->byCategory($fromP, $toP, 'income');
    assertTest(count($incByCat) === 1 && $incByCat[0]['name'] === 'Billetterie' && feq($incByCat[0]['share_pct'] ?? -1, 100), "byCategory recettes : Billetterie 100 %");
    $e = rule(fn () => $finK->byCategory($fromP, $toP, 'zzz'));
    assertTest(code($e) === 'FINANCE_INVALID', "byCategory() : type invalide refusé", code($e));

    assertTest(FinanceRepository::formatDzd(null) === '—' && FinanceRepository::formatMargin(null) === '—' && FinanceRepository::formatCostPerKm(null) === '—', "Formatage : les valeurs indéfinies s'affichent « — »");
    assertTest(FinanceRepository::formatDzd(1234.5) === '1 234,50 DZD' && str_ends_with(FinanceRepository::formatCostPerKm(21.56), 'DZD/km'), "Formatage : montants DZD et DZD/km");

    // Entreprise vide : tous les KPIs à zéro / indéfinis, aucun crash.
    $tE = makeCompany('Vide');
    $finE = new FinanceRepository($tE);
    $ovE = $finE->overview($fromP, $toP);
    assertTest(feq($ovE['income'], 0) && feq($ovE['expense'], 0) && feq($ovE['net'], 0) && $ovE['margin_pct'] === null && $ovE['km'] === null && $ovE['cost_per_km'] === null && $ovE['income_count'] === 0, "Entreprise vide : overview à zéro, ratios indéfinis");
    assertTest($finE->byBus($fromP, $toP) === [] && $finE->byRoute($fromP, $toP) === [] && $finE->byCategory($fromP, $toP) === [], "Entreprise vide : par bus / par ligne / par catégorie vides");
    assertTest($finE->monthlySeries() === [], "Entreprise vide : série mensuelle vide sans période explicite");

    // ------------------------------------------------------------------ 6. Série mensuelle + isolation des KPIs
    echo "\n[6/7] Série mensuelle Recettes vs Dépenses et isolation...\n";

    $tM  = makeCompany('Mensuel');
    $uM  = addUser($tM, 'admin');
    seedCategories($tM);
    $finM = new FinanceRepository($tM);
    $catM = new TransactionCategoryRepository($tM);
    $txM  = new TransactionRepository($tM);
    $bilM = (int) $catM->findByNameAndType('Billetterie', 'income')['id'];
    $carbM = (int) $catM->findByNameAndType('Carburant', 'expense')['id'];
    $txM->create(['category_id' => $bilM, 'payment_method_id' => $cashId, 'amount' => '10000', 'transaction_date' => '2025-01-15'], $uM);
    $txM->create(['category_id' => $carbM, 'payment_method_id' => $cashId, 'amount' => '3000', 'transaction_date' => '2025-01-20'], $uM);
    $txM->create(['category_id' => $bilM, 'payment_method_id' => $cashId, 'amount' => '5000', 'transaction_date' => '2025-03-10'], $uM);
    $txM->create(['category_id' => $carbM, 'payment_method_id' => $cashId, 'amount' => '7000', 'transaction_date' => '2025-03-10'], $uM);

    $series = $finM->monthlySeries('2025-01-01', '2025-04-30');
    assertTest(count($series) === 4 && $series[0]['month'] === '2025-01' && $series[3]['month'] === '2025-04', "monthlySeries() : un point par mois, bornes incluses");
    assertTest(feq($series[0]['income'], 10000) && feq($series[0]['expense'], 3000) && feq($series[0]['net'], 7000), "monthlySeries() 2025-01 : 10 000 / 3 000 / 7 000");
    assertTest(feq($series[1]['income'], 0) && feq($series[1]['expense'], 0) && feq($series[1]['net'], 0), "monthlySeries() 2025-02 : mois sans mouvement à zéro");
    assertTest(feq($series[2]['income'], 5000) && feq($series[2]['expense'], 7000) && feq($series[2]['net'], -2000), "monthlySeries() 2025-03 : 5 000 / 7 000 / -2 000");

    $seriesAuto = $finM->monthlySeries();
    assertTest(count($seriesAuto) === 3 && $seriesAuto[0]['month'] === '2025-01' && $seriesAuto[2]['month'] === '2025-03', "monthlySeries() sans bornes : du premier au dernier mois mouvementé");

    $e = rule(fn () => $finM->monthlySeries('2020-01-01', '2035-01-01'));
    assertTest(code($e) === 'FINANCE_PERIOD_INVALID', "monthlySeries() : plus de 120 mois refusé", code($e));

    $finB = new FinanceRepository($tB);
    $platesK = array_column($finK->byBus(), 'plate_number');
    $platesB = array_column($finB->byBus(), 'plate_number');
    assertTest(!in_array('L7-FB1', $platesK, true) && in_array('L7-FB1', $platesB, true), "Isolation KPIs : les bus de B n'apparaissent pas chez K (et réciproquement)");
    assertTest(feq($finB->overview()['expense'], 300), "Isolation KPIs : l'overview de B ne compte que ses propres dépenses (plein 300 DZD)");

    // ------------------------------------------------------------------ 7. Non-régression rapide Lot 6
    echo "\n[7/7] Non-régression rapide Lot 6 (maintenance 51012, consommation, incidents)...\n";

    $tR  = makeCompany('Régression');
    $uR  = addUser($tR, 'admin');
    $mtR = new MaintenanceRepository($tR);
    $fuR = new FuelLogRepository($tR);

    $insR = new InsurancePolicyRepository($tR);
    $ctR  = new TechnicalInspectionRepository($tR);
    $busR = addBus($tR, 'L7-R01');
    $polR = $insR->create(['bus_id' => $busR, 'insurer' => 'CAAT', 'policy_number' => 'L7-R-POL', 'starts_on' => $day(-30), 'expires_on' => $day(335), 'premium_amount' => '80000']);
    $ctR->create(['bus_id' => $busR, 'inspected_on' => $day(-30), 'next_due_on' => $day(300), 'result' => 'passed', 'cost' => '4500']);
    assertTest($insR->findOrFail($polR)['premium_amount'] === '80000.00', "Lot 6 : assurance toujours créable");

    $busR2  = addBus($tR, 'L7-R02');
    $routeR = network($tR, 'LR');
    $depR   = (new DepartureRepository($tR))->createOneOff($routeR, $day(21), '09:00');
    $d21 = $day(21);
    $mtR->schedule(['bus_id' => $busR2, 'maintenance_type' => 'preventive', 'starts_at' => $mtR->toUtc("{$d21} 08:00"), 'ends_at' => $mtR->toUtc("{$d21} 18:00")]);
    $e = rule(fn () => (new DepartureService($tR, false))->assignBus($depR, $busR2));
    assertTest($e !== null && code($e) === 'BUS_IN_MAINTENANCE', "Lot 6 : bus immobilisé refusé à l'affectation (51012)", code($e));

    $busR3 = addBus($tR, 'L7-R03', 1000);
    foreach ([[40, 1, 1000, 30], [30, 2, 1500, 40], [20, 3, 2100, 45]] as [$ago, $n, $km, $l]) {
        $fuR->record(['bus_id' => $busR3, 'filled_at' => gmdate('Y-m-d H:i:s', time() - (int) ($ago * 3600 * 24 / 4)), 'liters' => (string) $l, 'unit_price' => '29', 'mileage_km' => $km]);
    }
    $sumR = $fuR->summary($busR3, $day(-30), $day(1));
    assertTest($sumR['fills'] === 3 && $sumR['liters'] === 115.0 && $sumR['km'] === 1100 && $sumR['l_per_100km'] === 7.73, "Lot 6 : consommation carburant inchangée (7,73 L/100 km)", json_encode($sumR));

    $incR = new IncidentRepository($tR);
    $iR = $incR->report(['type' => 'breakdown', 'severity' => 'major', 'occurred_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'description' => 'Panne test Lot 7', 'bus_id' => $busR], $uR);
    $incR->changeStatus($iR, 'in_progress');
    $incR->changeStatus($iR, 'resolved', 'Réparé');
    assertTest($incR->findOrFail($iR)['status'] === 'resolved', "Lot 6 : workflow d'incident inchangé");

} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . get_class($e) . ' : ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

echo "\n=======================================================\n";
echo "Résultat Lot 7 - Partie 1 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Finances, liaison automatique anti-doublon et KPIs DZD : couche données 100% VALIDÉE !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
