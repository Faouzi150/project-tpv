<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 4 - Etape 1 : quotas d'abonnement sur BusRepository / DriverRepository.
 * Crée des entreprises de test (RC-LOT4-xxxxx) avec les formules essentiel (5 bus / 10 chauffeurs),
 * entreprise (illimité) et une entreprise sans abonnement.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot4_quotas.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\QuotaExceededException;
use App\Repositories\BusRepository;
use App\Repositories\DriverRepository;
use App\Repositories\SubscriptionRepository;

echo "=== Tests Lot 4 - Etape 1 (quotas flotte) ===\n\n";

$testsPassed = 0;
$testsFailed = 0;

function assertTest(bool $condition, string $description): void
{
    global $testsPassed, $testsFailed;
    if ($condition) {
        echo "  [OK] " . $description . "\n";
        $testsPassed++;
    } else {
        echo "  [ÉCHEC] " . $description . "\n";
        $testsFailed++;
    }
}

/** Exécute $fn et renvoie la QuotaExceededException levée (ou null si rien n'est levé). */
function expectQuota(callable $fn): ?QuotaExceededException
{
    try {
        $fn();
    } catch (QuotaExceededException $e) {
        return $e;
    }
    return null;
}

/** Crée une entreprise active de test ; $planCode = null : aucune souscription. */
function makeCompany(?string $planCode, string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot4 {$label} {$uniq}";

    $companyId = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-LOT4-{$uniq}", "lot4_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );

    if ($planCode !== null) {
        $plan = Database::selectOne('SELECT id FROM plans WHERE code = ?', [$planCode]);
        if ($plan === null) {
            throw new RuntimeException("Formule introuvable : {$planCode} (exécutez seed_plans.sql).");
        }
        Database::execute(
            "INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at)
             VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)",
            [$companyId, (int) $plan['id']]
        );
    }

    return new Tenant($companyId, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function busData(string $plate): array
{
    return ['plate_number' => $plate, 'fleet_number' => 'F-' . $plate, 'brand' => 'Scania', 'model' => 'Touring',
            'manufacture_year' => 2024, 'seats' => 50, 'fuel_type' => 'diesel', 'status' => 'active'];
}

function driverData(string $license, string $last = 'Test'): array
{
    return ['first_name' => 'Chauffeur', 'last_name' => $last, 'license_number' => $license,
            'license_expires_on' => '2030-01-01', 'status' => 'active'];
}

try {
    // ---------------------------------------------------------------- Bus (essentiel : 5)
    echo "[1/4] Plafond de bus (formule essentiel = 5)...\n";
    $tA   = makeCompany('essentiel', 'Essentiel');
    $buses = new BusRepository($tA);

    $ids = [];
    for ($i = 1; $i <= 5; $i++) {
        $ids[$i] = $buses->create(busData("Q4-{$i}"));
    }
    assertTest($buses->count() === 5, "5 bus créés (plafond atteint)");

    $e = expectQuota(fn () => $buses->create(busData('Q4-6')));
    assertTest($e !== null, "Le 6e bus est refusé (QuotaExceededException)");
    assertTest($e !== null && $e->resource() === 'buses' && $e->limit() === 5, "L'exception porte resource = buses et limit = 5");
    assertTest($buses->count() === 5 && $buses->findByPlate('Q4-6') === null, "Aucun bus Q4-6 n'a été inséré");

    $buses->delete($ids[1]);
    assertTest($buses->count() === 4, "Après suppression logique, le bus ne compte plus dans le quota");
    $reuse = $buses->create(busData('Q4-1'));
    assertTest($reuse > 0 && $buses->count() === 5, "On peut recréer un bus avec la plaque supprimée (Q4-1)");

    $self = $buses->findByPlate('Q4-2');
    assertTest($self !== null && $buses->findByPlate('Q4-2', (int) $self['id']) === null, "findByPlate() avec excludeId ignore le bus lui-même");

    $buses->update($ids[3], ['status' => 'maintenance']);
    $s1 = $buses->search(['status' => 'maintenance']);
    assertTest($s1['total'] === 1 && $s1['items'][0]['plate_number'] === 'Q4-3', "search() filtre par statut");
    $s2 = $buses->search(['q' => 'Q4-'], 1, 2);
    assertTest($s2['total'] === 5 && count($s2['items']) === 2 && $s2['pages'] === 3, "search() : recherche texte et pagination (5 résultats, 2 par page, 3 pages)");
    $s3 = $buses->search(['q' => '%']);
    assertTest($s3['total'] === 0, "search() : le caractère % est échappé (aucun faux positif)");

    $usage = (new SubscriptionRepository($tA))->usage();
    assertTest($usage['buses']['used'] === 5 && $usage['buses']['limit'] === 5, "usage() renvoie 5 / 5 pour les bus");

    // ---------------------------------------------------------------- Chauffeurs (essentiel : 10)
    echo "\n[2/4] Plafond de chauffeurs (formule essentiel = 10)...\n";
    $drivers = new DriverRepository($tA);
    for ($i = 1; $i <= 10; $i++) {
        $drivers->create(driverData("L4-{$i}", "Nom{$i}"));
    }
    assertTest($drivers->count() === 10, "10 chauffeurs créés (plafond atteint)");

    $e = expectQuota(fn () => $drivers->create(driverData('L4-11')));
    assertTest($e !== null && $e->resource() === 'drivers' && $e->limit() === 10, "Le 11e chauffeur est refusé (limit = 10)");

    $dSelf = $drivers->findByLicense('L4-5');
    assertTest($dSelf !== null && $drivers->findByLicense('L4-5', (int) $dSelf['id']) === null, "findByLicense() avec excludeId ignore le chauffeur lui-même");
    $d1 = $drivers->search(['q' => 'Nom1']);
    assertTest($d1['total'] === 2, "search() chauffeurs : 'Nom1' trouve Nom1 et Nom10");

    // ---------------------------------------------------------------- Illimité
    echo "\n[3/4] Formule entreprise (illimitée)...\n";
    $tB = makeCompany('entreprise', 'Entreprise');
    $busesB = new BusRepository($tB);
    for ($i = 1; $i <= 6; $i++) {
        $busesB->create(busData("Q4B-{$i}"));
    }
    assertTest($busesB->count() === 6, "6 bus créés sans limite (au-delà du plafond de la formule essentiel)");
    $uB = (new SubscriptionRepository($tB))->usage();
    assertTest($uB['buses']['limit'] === null, "usage() renvoie limit = null (illimité)");

    // ---------------------------------------------------------------- Sans abonnement
    echo "\n[4/4] Entreprise sans abonnement ouvert...\n";
    $tC = makeCompany(null, 'SansAbo');
    $e = expectQuota(fn () => (new BusRepository($tC))->create(busData('Q4C-1')));
    assertTest($e !== null && $e->limit() === 0, "Ajout de bus refusé sans abonnement");
    $e = expectQuota(fn () => (new DriverRepository($tC))->create(driverData('L4C-1')));
    assertTest($e !== null && $e->limit() === 0, "Ajout de chauffeur refusé sans abonnement");
    assertTest((new SubscriptionRepository($tC))->current() === null, "current() renvoie null sans abonnement");
    assertTest((new BusRepository($tC))->count() === 0, "Aucun bus inséré pour l'entreprise sans abonnement");

} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

echo "\n=======================================================\n";
echo "Résultat Lot 4 - Etape 1 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Quotas flotte (bus / chauffeurs) 100% VALIDÉS !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
