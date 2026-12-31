<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 6 - Etape 1 : parc, conformité, maintenance, carburant, incidents, documents et alertes.
 * Vérifie les repositories et services, les règles métier (dont le blocage d'affectation d'un bus en maintenance,
 * erreur SQL 51012), les alertes de vidange tous les 5 000 km, les alertes d'expiration (J-30), le stockage sécurisé
 * des documents et l'isolation entre entreprises. Crée des entreprises de test (RC-L6-xxxxx).
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_repos.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ScheduleConflictException;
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
use App\Services\DocumentService;
use App\Services\FleetAlertService;

echo "=== Tests Lot 6 - Etape 1 (parc, conformité, maintenance, carburant, incidents, documents) ===\n\n";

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

function makeCompany(string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Lot6 {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L6-{$uniq}", "l6_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function addUser(Tenant $t, string $label): int
{
    $uniq = (string) random_int(100000, 999999);
    return Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (?, 'company', ?, ?, 'Test', ?, 'active')",
        [$t->id(), "l6_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), ucfirst($label)]
    );
}

function addBus(Tenant $t, string $plate, int $mileage = 0, string $status = 'active'): int
{
    return (new BusRepository($t))->insert([
        'plate_number' => $plate, 'brand' => 'Mercedes', 'model' => 'Travego', 'seats' => 50,
        'fuel_type' => 'diesel', 'mileage_km' => $mileage, 'status' => $status,
    ]);
}

function addDriver(Tenant $t, string $license, string $expires = '2040-01-01', string $status = 'active', ?int $userId = null): int
{
    return (new DriverRepository($t))->insert([
        'first_name' => 'Chauffeur', 'last_name' => $license, 'license_number' => $license,
        'license_expires_on' => $expires, 'status' => $status, 'user_id' => $userId,
    ]);
}

/** Ligne active de 2 arrêts (240 min) pour pouvoir créer des départs. */
function network(Tenant $t): int
{
    $stops  = new StopRepository($t);
    $routes = new RouteRepository($t);
    $s1 = $stops->insert(['name' => 'Gare A', 'city' => 'Sétif']);
    $s2 = $stops->insert(['name' => 'Gare B', 'city' => 'Alger']);
    $id = $routes->create(['code' => 'LN', 'name' => 'Test', 'distance_km' => 300, 'duration_min' => 240]);
    $routes->replaceStops($id, [
        ['stop_id' => $s1, 'offset_minutes' => 0,   'distance_from_start_km' => 0],
        ['stop_id' => $s2, 'offset_minutes' => 240, 'distance_from_start_km' => 300],
    ]);
    $routes->update($id, ['status' => 'active']);
    return $id;
}

function row(string $table, int $id): array
{
    return Database::selectOne("SELECT * FROM {$table} WHERE id = ?", [$id]) ?? [];
}

/** @param list<array<string, mixed>> $alerts */
function pick(array $alerts, string $kind, int $subjectId): ?array
{
    foreach ($alerts as $a) {
        if ($a['kind'] === $kind && $a['subject_id'] === $subjectId) {
            return $a;
        }
    }
    return null;
}

try {
    $tA = makeCompany('A');
    $tB = makeCompany('B');
    $uA = addUser($tA, 'admin');

    $tz    = new DateTimeZone('Africa/Algiers');
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $day   = static fn (int $n): string => (new DateTimeImmutable($today))->modify(sprintf('%+d days', $n))->format('Y-m-d');

    $insA  = new InsurancePolicyRepository($tA);
    $ctA   = new TechnicalInspectionRepository($tA);
    $mtA   = new MaintenanceRepository($tA);
    $fuelA = new FuelLogRepository($tA);
    $incA  = new IncidentRepository($tA);

    // ------------------------------------------------------------------ 1. Assurances
    echo "[1/9] Assurances...\n";
    $b1   = addBus($tA, 'L6-001');
    $busB = addBus($tB, 'L6-B01');
    $pol  = ['bus_id' => $b1, 'insurer' => 'CAAT', 'policy_number' => 'POL-001', 'starts_on' => $day(-30), 'expires_on' => $day(335), 'premium_amount' => '85000'];

    $p1 = $insA->create($pol);
    assertTest($p1 > 0 && $insA->findOrFail($p1)['status'] === 'active' && $insA->findOrFail($p1)['premium_amount'] === '85000.00', "Police créée (statut actif, prime 85 000,00)");
    $e = rule(fn () => $insA->create($pol));
    assertTest(code($e) === 'INSURANCE_DUPLICATE', "N° de police en double refusé", code($e));
    $e = rule(fn () => $insA->create(array_merge($pol, ['policy_number' => 'P2', 'expires_on' => $day(-30)])));
    assertTest(code($e) === 'INSURANCE_INVALID', "Échéance non postérieure au début refusée", code($e));
    $e = rule(fn () => $insA->create(array_merge($pol, ['policy_number' => 'P3', 'insurer' => ' '])));
    assertTest(code($e) === 'INSURANCE_INVALID', "Assureur vide refusé", code($e));
    $e = rule(fn () => $insA->create(array_merge($pol, ['policy_number' => 'P4', 'premium_amount' => '-5'])));
    assertTest(code($e) === 'INSURANCE_INVALID', "Prime négative refusée", code($e));
    $e = rule(fn () => $insA->create(array_merge($pol, ['policy_number' => 'P5', 'status' => 'zzz'])));
    assertTest(code($e) === 'INSURANCE_INVALID', "Statut invalide refusé", code($e));
    assertTest(throws(fn () => $insA->create(array_merge($pol, ['bus_id' => $busB, 'policy_number' => 'P6'])), NotFoundException::class), "Police sur le bus d'une autre entreprise : 404");

    assertTest($insA->update($p1, ['premium_amount' => '90000']) >= 0 && $insA->findOrFail($p1)['premium_amount'] === '90000.00', "Modification de la prime");
    assertTest($insA->update($p1, ['policy_number' => 'POL-001', 'insurer' => 'SAA']) >= 0 && $insA->findOrFail($p1)['insurer'] === 'SAA', "Modifier une police en gardant son numéro : accepté");
    $p2 = $insA->create(array_merge($pol, ['policy_number' => 'POL-000', 'starts_on' => $day(-400), 'expires_on' => $day(-35)]));
    $e = rule(fn () => $insA->update($p2, ['policy_number' => 'POL-001']));
    assertTest(code($e) === 'INSURANCE_DUPLICATE', "Renommer vers un numéro déjà pris refusé", code($e));
    $e = rule(fn () => $insA->update($p1, ['bus_id' => addBus($tA, 'L6-002')]));
    assertTest(code($e) === 'INSURANCE_BUS_LOCKED', "Le bus d'une police ne change pas", code($e));

    $list = $insA->forBus($b1);
    assertTest(count($list) === 2 && (int) $list[0]['id'] === $p1, "forBus() : la police la plus récente en premier");
    $r = $insA->search(['q' => 'SAA']);
    assertTest($r['total'] === 1 && $r['items'][0]['plate_number'] === 'L6-001', "search() par assureur avec plaque du bus");
    $r = $insA->search(['expires_before' => $day(0)]);
    assertTest($r['total'] === 1, "search() : polices échues avant aujourd'hui");
    assertTest($insA->search(['q' => '%'])['total'] === 0, "search() : le caractère % est échappé");
    assertTest($insA->expireOutdated($today) === 1 && $insA->findOrFail($p2)['status'] === 'expired', "expireOutdated() passe la police échue en « expired »");
    assertTest((new InsurancePolicyRepository($tB))->find($p1) === null, "L'entreprise B ne voit pas les polices de A");

    // ------------------------------------------------------------------ 2. Contrôles techniques
    echo "\n[2/9] Contrôles techniques...\n";
    $ctData = ['bus_id' => $b1, 'inspected_on' => $day(-60), 'next_due_on' => $day(300), 'result' => 'passed', 'center' => 'CTA Sétif', 'cost' => '4500'];
    $c1 = $ctA->create($ctData);
    assertTest($c1 > 0 && $ctA->findOrFail($c1)['cost'] === '4500.00', "Contrôle technique créé");
    $e = rule(fn () => $ctA->create(array_merge($ctData, ['next_due_on' => $day(-60)])));
    assertTest(code($e) === 'INSPECTION_INVALID', "Prochaine échéance non postérieure : refusée", code($e));
    $e = rule(fn () => $ctA->create(array_merge($ctData, ['result' => 'ok'])));
    assertTest(code($e) === 'INSPECTION_INVALID', "Résultat invalide refusé", code($e));
    $e = rule(fn () => $ctA->create(array_merge($ctData, ['cost' => '-1'])));
    assertTest(code($e) === 'INSPECTION_INVALID', "Coût négatif refusé", code($e));
    assertTest(throws(fn () => $ctA->create(array_merge($ctData, ['bus_id' => $busB])), NotFoundException::class), "Contrôle sur le bus d'une autre entreprise : 404");

    $c2 = $ctA->create(array_merge($ctData, ['inspected_on' => $day(-10), 'next_due_on' => $day(20), 'result' => 'failed']));
    $c0 = $ctA->create(array_merge($ctData, ['inspected_on' => $day(-200), 'next_due_on' => $day(165)]));
    assertTest((int) $ctA->latestForBus($b1)['id'] === $c2, "latestForBus() : le contrôle le plus récent fait foi (échec)");
    assertTest(count($ctA->forBus($b1)) === 3, "forBus() : 3 contrôles");
    $ctA->update($c2, ['result' => 'passed_with_remarks']);
    assertTest($ctA->findOrFail($c2)['result'] === 'passed_with_remarks', "Modification du résultat");
    $e = rule(fn () => $ctA->update($c2, ['bus_id' => addBus($tA, 'L6-003')]));
    assertTest(code($e) === 'INSPECTION_BUS_LOCKED', "Le bus d'un contrôle ne change pas", code($e));
    assertTest($ctA->search(['due_before' => $day(30)])['total'] === 1 && $ctA->search(['due_before' => $day(400)])['total'] === 3, "search() : échéances avant une date (1 dans les 30 jours, 3 dans l'année)");
    assertTest($ctA->search(['q' => 'L6-001'])['total'] === 3, "search() par plaque");
    assertTest((new TechnicalInspectionRepository($tB))->find($c1) === null, "L'entreprise B ne voit pas les contrôles de A");

    // ------------------------------------------------------------------ 3. Maintenance
    echo "\n[3/9] Maintenance : règles, transitions, conflits avec les départs...\n";
    $b2 = addBus($tA, 'L6-M01', 12000);
    $d20 = $day(20);
    $ws  = $mtA->toUtc("{$d20} 09:00");
    $we  = $mtA->toUtc("{$d20} 12:00");
    assertTest($ws === "{$d20} 08:00:00", "toUtc() : 09:00 locale = 08:00 UTC", $ws);
    assertTest($mtA->toLocal($ws, 'H:i') === '09:00', "toLocal() : 08:00 UTC = 09:00 locale");
    $e = rule(fn () => $mtA->toUtc('demain'));
    assertTest(code($e) === 'DATETIME_INVALID', "Date locale invalide refusée", code($e));

    $mData = ['bus_id' => $b2, 'maintenance_type' => 'preventive', 'starts_at' => $ws, 'ends_at' => $we, 'description' => 'Vidange', 'cost' => '18000', 'supplier' => 'Garage Central'];
    $m1 = $mtA->schedule($mData);
    $r1 = $mtA->findOrFail($m1);
    assertTest($r1['status'] === 'planned' && (int) $r1['blocks_bus'] === 1 && $r1['cost'] === '18000.00', "Maintenance préventive planifiée (bloque le bus par défaut)");
    foreach ([
        'type invalide'        => array_merge($mData, ['maintenance_type' => 'x']),
        'fin avant le début'   => array_merge($mData, ['ends_at' => $mtA->toUtc("{$d20} 07:00")]),
        'coût négatif'         => array_merge($mData, ['cost' => '-1']),
        'kilométrage invalide' => array_merge($mData, ['mileage_km' => 'abc']),
        'statut annulée'       => array_merge($mData, ['status' => 'cancelled']),
        'début manquant'       => array_merge($mData, ['starts_at' => '']),
    ] as $label => $payload) {
        $e = rule(fn () => $mtA->schedule($payload));
        assertTest(code($e) === 'MAINTENANCE_INVALID', "Maintenance refusée : {$label}", code($e));
    }
    $e = rule(fn () => $mtA->schedule(array_merge($mData, ['status' => 'done'])));
    assertTest(code($e) === 'MAINTENANCE_MILEAGE_REQUIRED', "Préventive terminée sans kilométrage refusée", code($e));
    assertTest(throws(fn () => $mtA->schedule(array_merge($mData, ['bus_id' => $busB])), NotFoundException::class), "Maintenance sur le bus d'une autre entreprise : 404");
    $e = rule(fn () => $mtA->schedule(array_merge($mData, ['bus_id' => addBus($tA, 'L6-SOLD', 0, 'sold')])));
    assertTest(code($e) === 'BUS_SOLD', "Maintenance sur un bus vendu refusée", code($e));

    $e = rule(fn () => $mtA->update($m1, ['status' => 'done']));
    assertTest(code($e) === 'MAINTENANCE_STATUS_ACTION', "Le statut ne change que par les actions", code($e));
    $e = rule(fn () => $mtA->update($m1, ['bus_id' => $b1]));
    assertTest(code($e) === 'MAINTENANCE_BUS_LOCKED', "Le bus d'une maintenance ne change pas", code($e));
    $mtA->update($m1, ['description' => 'Vidange + filtres']);
    assertTest($mtA->findOrFail($m1)['description'] === 'Vidange + filtres', "Modification d'une maintenance planifiée");

    $mtA->start($m1);
    assertTest($mtA->findOrFail($m1)['status'] === 'in_progress', "start() : planned -> in_progress");
    $e = rule(fn () => $mtA->start($m1));
    assertTest(code($e) === 'MAINTENANCE_STATE', "start() sur une maintenance déjà en cours refusé", code($e));
    $e = rule(fn () => $mtA->complete($m1, ['ends_at' => $we]));
    assertTest(code($e) === 'MAINTENANCE_MILEAGE_REQUIRED', "complete() d'une préventive sans kilométrage refusé", code($e));
    $e = rule(fn () => $mtA->complete($m1, ['ends_at' => $we, 'mileage_km' => 11000]));
    assertTest(code($e) === 'MILEAGE_DECREASE' && $mtA->findOrFail($m1)['status'] === 'in_progress', "Kilométrage inférieur à celui du bus : refusé, la maintenance reste en cours", code($e));
    $mtA->complete($m1, ['ends_at' => $we, 'mileage_km' => 12500, 'cost' => '19500']);
    $r1 = $mtA->findOrFail($m1);
    assertTest($r1['status'] === 'done' && $r1['ends_at'] === $we && $r1['cost'] === '19500.00' && (int) $r1['mileage_km'] === 12500, "complete() : terminée, coût et kilométrage enregistrés");
    assertTest((int) row('buses', $b2)['mileage_km'] === 12500, "Le kilométrage du bus passe à 12 500 km");
    assertTest((int) $mtA->lastPreventiveDone($b2)['id'] === $m1, "lastPreventiveDone() renvoie la vidange à 12 500 km");
    foreach (['complete' => fn () => $mtA->complete($m1), 'cancel' => fn () => $mtA->cancel($m1), 'delete' => fn () => $mtA->delete($m1)] as $action => $fn) {
        $e = rule($fn);
        assertTest(code($e) === 'MAINTENANCE_STATE', "Maintenance terminée : {$action} refusé", code($e));
    }
    $e = rule(fn () => $mtA->update($m1, ['description' => 'x']));
    assertTest(code($e) === 'MAINTENANCE_LOCKED', "Maintenance terminée : modification refusée", code($e));

    $hist = $mtA->schedule(['bus_id' => $b2, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc($day(-5) . ' 10:00'), 'status' => 'done', 'cost' => 3000]);
    assertTest($mtA->findOrFail($hist)['ends_at'] !== null, "Maintenance historique « done » : fin renseignée automatiquement");
    $m2 = $mtA->schedule(['bus_id' => $b2, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc($day(25) . ' 09:00'), 'ends_at' => $mtA->toUtc($day(25) . ' 12:00')]);
    $mtA->cancel($m2);
    assertTest($mtA->findOrFail($m2)['status'] === 'cancelled' && $mtA->delete($m2) && $mtA->find($m2) === null, "Maintenance annulée puis supprimée (suppression logique)");
    $r = $mtA->search(['bus_id' => $b2, 'type' => 'preventive', 'status' => 'done']);
    assertTest($r['total'] === 1 && $r['items'][0]['plate_number'] === 'L6-M01', "search() : bus + type + statut");
    $r = $mtA->search(['date_from' => $day(-5), 'date_to' => $day(-5)]);
    assertTest($r['total'] === 1, "search() : filtre par jour local");

    // conflits avec les départs
    $route = network($tA);
    $deps  = new DepartureRepository($tA);
    $svc   = new DepartureService($tA, false);
    $b3 = addBus($tA, 'L6-M03');
    $dr = addDriver($tA, 'L6-D01');
    $dX = $deps->createOneOff($route, $d20, '08:00');          // 08:00 - 12:00 locale
    $svc->assign($dX, $b3, $dr);
    $e = rule(fn () => $mtA->schedule(['bus_id' => $b3, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$d20} 10:00"), 'ends_at' => $mtA->toUtc("{$d20} 11:00")]));
    assertTest(code($e) === 'MAINTENANCE_CONFLICT', "Immobiliser un bus déjà affecté sur la période : refusé", code($e));
    assertTest($e !== null && str_contains($e->getMessage(), 'départ(s)'), "Le message nomme les départs en cause");
    $mFree = $mtA->schedule(['bus_id' => $b3, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$d20} 14:00"), 'ends_at' => $mtA->toUtc("{$d20} 16:00")]);
    assertTest($mFree > 0, "Maintenance après le départ : acceptée");
    $mSoft = $mtA->schedule(['bus_id' => $b3, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$d20} 10:00"), 'ends_at' => $mtA->toUtc("{$d20} 11:00"), 'blocks_bus' => 0]);
    assertTest($mSoft > 0 && (int) $mtA->findOrFail($mSoft)['blocks_bus'] === 0, "Maintenance qui ne bloque pas le bus : acceptée même pendant un départ");
    $e = rule(fn () => $mtA->update($mFree, ['starts_at' => $mtA->toUtc("{$d20} 11:00"), 'ends_at' => $mtA->toUtc("{$d20} 13:00")]));
    assertTest(code($e) === 'MAINTENANCE_CONFLICT', "Déplacer la maintenance sur le départ : refusé", code($e));
    assertTest(count($mtA->conflictingDepartures($b3, $mtA->toUtc("{$d20} 07:00"), null)) === 1, "conflictingDepartures() : fin NULL = sans limite");
    $deps->cancel($dX);
    $mOver = $mtA->schedule(['bus_id' => $b3, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$d20} 09:30"), 'ends_at' => $mtA->toUtc("{$d20} 11:30")]);
    assertTest($mOver > 0, "Départ annulé : le bus peut être immobilisé");

    // blocage d'affectation (BUS_IN_MAINTENANCE / 51012)
    echo "  -- blocage d'affectation par une maintenance (code SQL 51012)\n";
    $b4 = addBus($tA, 'L6-M04');
    $d21 = $day(21);
    $mBlock = $mtA->schedule(['bus_id' => $b4, 'maintenance_type' => 'preventive', 'starts_at' => $mtA->toUtc("{$d21} 08:00"), 'ends_at' => $mtA->toUtc("{$d21} 18:00")]);
    $dZ = $deps->createOneOff($route, $d21, '09:00');
    $e = rule(fn () => $svc->assignBus($dZ, $b4));
    assertTest($e instanceof ScheduleConflictException && code($e) === 'BUS_IN_MAINTENANCE', "Affecter un bus en maintenance : ScheduleConflictException BUS_IN_MAINTENANCE", code($e));
    assertTest($e !== null && str_contains($e->getMessage(), 'immobilisé'), "Message français : bus immobilisé par une maintenance");
    assertTest(row('departures', $dZ)['bus_id'] === null, "Aucun bus n'a été écrit sur le départ");
    $dep = $deps->findOrFail($dZ);
    $sqlErrno = null;
    try {
        Database::execute('CALL sp_assert_bus_available(?, ?, ?, ?, ?, 0)', [$tA->id(), $dZ, $b4, $dep['scheduled_departure_at'], $dep['scheduled_arrival_at']]);
    } catch (PDOException $ex) {
        $sqlErrno = (int) ($ex->errorInfo[1] ?? 0);
    }
    assertTest($sqlErrno === 51012, "sp_assert_bus_available lève l'erreur SQL 51012", (string) $sqlErrno);
    $mtA->cancel($mBlock);
    $svc->assignBus($dZ, $b4);
    assertTest((int) row('departures', $dZ)['bus_id'] === $b4, "Maintenance annulée : le bus peut être affecté");

    $b5 = addBus($tA, 'L6-M05');
    $d22 = $day(22);
    $mOpen = $mtA->schedule(['bus_id' => $b5, 'maintenance_type' => 'corrective', 'starts_at' => $mtA->toUtc("{$d22} 06:00"), 'status' => 'in_progress']);
    $dW = $deps->createOneOff($route, $d22, '08:00');
    $e = rule(fn () => $svc->assignBus($dW, $b5));
    assertTest(code($e) === 'BUS_IN_MAINTENANCE', "Maintenance sans date de fin : le bus reste bloqué", code($e));
    $mtA->complete($mOpen);
    $svc->assignBus($dW, $b5);
    assertTest((int) row('departures', $dW)['bus_id'] === $b5, "Maintenance terminée : le bus est de nouveau disponible");

    // ------------------------------------------------------------------ 4. Carburant
    echo "\n[4/9] Carburant...\n";
    $b6  = addBus($tA, 'L6-F01', 20000);
    $drF = addDriver($tA, 'L6-DF1');
    $t1  = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
    $f1  = $fuelA->record(['bus_id' => $b6, 'driver_id' => $drF, 'filled_at' => $t1, 'liters' => '40', 'unit_price' => '29.01', 'mileage_km' => 20100, 'station' => 'Naftal Sétif']);
    $fr  = $fuelA->findOrFail($f1);
    assertTest($fr['total_amount'] === '1160.40' && $fr['unit_price'] === '29.010', "Plein : total calculé (40 L x 29,01 = 1 160,40)");
    assertTest((int) row('buses', $b6)['mileage_km'] === 20100, "Le plein met à jour le kilométrage du bus (20 100 km)");
    assertTest($fr['transaction_id'] === null, "transaction_id reste NULL (dépense rattachée au lot Finances)");

    $base = ['bus_id' => $b6, 'filled_at' => $t1, 'liters' => '10', 'unit_price' => '29'];
    foreach ([
        'total incohérent'  => [array_merge($base, ['total_amount' => '500']), 'FUEL_TOTAL_MISMATCH'],
        'sans prix ni total' => [['bus_id' => $b6, 'filled_at' => $t1, 'liters' => '10'], 'FUEL_INVALID'],
        'zéro litre'        => [array_merge($base, ['liters' => '0']), 'FUEL_INVALID'],
        'prix négatif'      => [array_merge($base, ['unit_price' => '-1']), 'FUEL_INVALID'],
        'date future'       => [array_merge($base, ['filled_at' => gmdate('Y-m-d H:i:s', time() + 5 * 86400)]), 'FUEL_DATE_FUTURE'],
        'date invalide'     => [array_merge($base, ['filled_at' => 'hier']), 'FUEL_INVALID'],
        'km invalide'       => [array_merge($base, ['mileage_km' => '12.5']), 'FUEL_INVALID'],
    ] as $label => [$payload, $expected]) {
        $e = rule(fn () => $fuelA->record($payload));
        assertTest(code($e) === $expected, "Plein refusé : {$label}", code($e));
    }
    $f2 = $fuelA->record(['bus_id' => $b6, 'filled_at' => gmdate('Y-m-d H:i:s', time() - 86400), 'liters' => '50', 'total_amount' => '1500', 'mileage_km' => 20350]);
    assertTest($fuelA->findOrFail($f2)['unit_price'] === '30.000' && (int) row('buses', $b6)['mileage_km'] === 20350, "Total seul : prix unitaire calculé (30,000) et kilométrage à 20 350");

    $before = (int) Database::selectOne('SELECT COUNT(*) AS n FROM fuel_logs WHERE bus_id = ?', [$b6])['n'];
    $e = rule(fn () => $fuelA->record(['bus_id' => $b6, 'filled_at' => gmdate('Y-m-d H:i:s'), 'liters' => '20', 'unit_price' => '29', 'mileage_km' => 19000]));
    assertTest(code($e) === 'MILEAGE_DECREASE' && (int) row('buses', $b6)['mileage_km'] === 20350, "Compteur qui recule sur le relevé le plus récent : refusé, bus inchangé", code($e));
    assertTest($e !== null && str_contains($e->getMessage(), 'inférieur au kilométrage actuel'), "Message français sur le kilométrage");
    assertTest((int) Database::selectOne('SELECT COUNT(*) AS n FROM fuel_logs WHERE bus_id = ?', [$b6])['n'] === $before, "Aucun plein inséré après ce refus");
    $f0 = $fuelA->record(['bus_id' => $b6, 'filled_at' => gmdate('Y-m-d H:i:s', time() - 10 * 86400), 'liters' => '30', 'unit_price' => '29', 'mileage_km' => 19500]);
    assertTest($f0 > 0 && (int) row('buses', $b6)['mileage_km'] === 20350, "Saisie a posteriori (plein plus ancien) : acceptée, le kilométrage du bus ne recule pas");

    assertTest(throws(fn () => $fuelA->record(array_merge($base, ['driver_id' => addDriver($tB, 'L6-DB1')])), NotFoundException::class), "Chauffeur d'une autre entreprise : 404");
    assertTest(throws(fn () => $fuelA->record(array_merge($base, ['bus_id' => $busB])), NotFoundException::class), "Plein sur le bus d'une autre entreprise : 404");
    $e = rule(fn () => $fuelA->record(array_merge($base, ['bus_id' => addBus($tA, 'L6-F-SOLD', 0, 'sold')])));
    assertTest(code($e) === 'BUS_SOLD', "Plein sur un bus vendu refusé", code($e));

    $fuelA->update($f1, ['liters' => '50']);
    $fr = $fuelA->findOrFail($f1);
    assertTest($fr['liters'] === '50.00' && $fr['total_amount'] === '1450.50', "Modifier les litres recalcule le total (50 x 29,01 = 1 450,50)");
    $fuelA->update($f1, ['mileage_km' => 20400]);
    assertTest((int) row('buses', $b6)['mileage_km'] === 20400, "Modifier le kilométrage d'un plein le fait progresser sur le bus");
    $e = rule(fn () => $fuelA->update($f1, ['bus_id' => $b1]));
    assertTest(code($e) === 'FUEL_BUS_LOCKED', "Le bus d'un plein ne change pas", code($e));
    $e = rule(fn () => $fuelA->update($f1, ['total_amount' => '9999']));
    assertTest(code($e) === 'FUEL_TOTAL_MISMATCH', "Modification avec un total incohérent refusée", code($e));

    $b7 = addBus($tA, 'L6-F02', 1000);
    foreach ([[40, 1, 1000, 30], [30, 2, 1500, 40], [20, 3, 2100, 45]] as [$ago, $n, $km, $l]) {
        $fuelA->record(['bus_id' => $b7, 'filled_at' => gmdate('Y-m-d H:i:s', time() - $ago * 3600 * 24 / 4), 'liters' => (string) $l, 'unit_price' => '29', 'mileage_km' => $km]);
    }
    $sum = $fuelA->summary($b7, $day(-30), $day(1));
    assertTest($sum['fills'] === 3 && $sum['liters'] === 115.0 && $sum['km'] === 1100 && $sum['l_per_100km'] === 7.73, "summary() : 3 pleins, 115 L, 1 100 km, 7,73 L/100 km", json_encode($sum));
    assertTest($fuelA->summary(null, $day(-30), $day(1))['fills'] >= 6, "summary() de toute la flotte");
    $e = rule(fn () => $fuelA->summary($b7, $day(1), $day(-30)));
    assertTest(code($e) === 'FUEL_INVALID', "summary() : période inversée refusée", code($e));
    assertTest($fuelA->search(['bus_id' => $b7])['total'] === 3 && $fuelA->search(['bus_id' => $b6, 'driver_id' => $drF])['total'] === 1, "search() : bus et chauffeur");
    assertTest((new FuelLogRepository($tB))->find($f1) === null, "L'entreprise B ne voit pas les pleins de A");

    // ------------------------------------------------------------------ 5. Alertes de vidange
    echo "\n[5/9] Alertes de vidange tous les 5 000 km...\n";
    $tM   = makeCompany('Alertes vidange');
    $mtM  = new MaintenanceRepository($tM);
    $fuM  = new FuelLogRepository($tM);
    $alM  = static fn (?string $t = null): FleetAlertService => new FleetAlertService($tM, $t ?? $today);
    $oil  = static fn (int $busId): ?array => pick($alM()->maintenanceAlerts(), 'oil_change', $busId);
    $past = static fn (int $hoursAgo): string => gmdate('Y-m-d H:i:s', time() - $hoursAgo * 3600);

    $ob = addBus($tM, 'OIL-001', 14000);
    $mtM->schedule(['bus_id' => $ob, 'maintenance_type' => 'preventive', 'starts_at' => $past(2000), 'status' => 'done', 'mileage_km' => 10000]);
    assertTest($oil($ob) === null, "Dernière vidange à 10 000 km, compteur à 14 000 : aucune alerte (1 000 km restants)");

    $fuM->record(['bus_id' => $ob, 'filled_at' => $past(30), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 14499]);
    assertTest($oil($ob) === null, "14 499 km : 501 km restants, pas encore d'alerte");
    $fuM->record(['bus_id' => $ob, 'filled_at' => $past(20), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 14500]);
    $a = $oil($ob);
    assertTest($a !== null && $a['level'] === 'due_soon' && $a['severity'] === 'warning' && $a['remaining_km'] === 500 && $a['next_due_km'] === 15000, "Le plein à 14 500 km déclenche « vidange à prévoir » (500 km restants)", json_encode($a));
    assertTest($a !== null && str_contains($a['message'], 'dans 500 km'), "Message : « Vidange à prévoir dans 500 km »");
    $fuM->record(['bus_id' => $ob, 'filled_at' => $past(10), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 15000]);
    $a = $oil($ob);
    assertTest($a !== null && $a['level'] === 'overdue' && $a['severity'] === 'critical' && $a['remaining_km'] === 0, "15 000 km : vidange due (critique)", json_encode($a));
    $fuM->record(['bus_id' => $ob, 'filled_at' => $past(5), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 15200]);
    $a = $oil($ob);
    assertTest($a !== null && $a['remaining_km'] === -200 && str_contains($a['message'], 'dépassée de 200 km') && $a['last_service_km'] === 10000, "15 200 km : vidange dépassée de 200 km", json_encode($a));

    $mtM->schedule(['bus_id' => $ob, 'maintenance_type' => 'preventive', 'starts_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
    assertTest(str_contains((string) ($oil($ob)['message'] ?? ''), 'déjà planifiée'), "Une maintenance préventive planifiée est signalée dans l'alerte");

    $mtM->schedule(['bus_id' => $ob, 'maintenance_type' => 'corrective', 'starts_at' => $past(3), 'status' => 'done', 'mileage_km' => 15300]);
    assertTest($oil($ob) !== null && $oil($ob)['last_service_km'] === 10000, "Une maintenance corrective ne remet pas le compteur de vidange à zéro");
    $mtM->schedule(['bus_id' => $ob, 'maintenance_type' => 'preventive', 'starts_at' => $past(2), 'status' => 'done', 'mileage_km' => 15300, 'blocks_bus' => 0]);
    assertTest($oil($ob) === null, "Nouvelle vidange à 15 300 km : l'alerte disparaît (prochaine à 20 300 km)");
    $fuM->record(['bus_id' => $ob, 'filled_at' => $past(1), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 19700]);
    assertTest($oil($ob) === null, "19 700 km : 600 km avant la prochaine échéance (20 300 km), pas d'alerte");
    $fuM->record(['bus_id' => $ob, 'filled_at' => gmdate('Y-m-d H:i:s'), 'liters' => '40', 'unit_price' => '29', 'mileage_km' => 20000]);
    assertTest($oil($ob) !== null && $oil($ob)['next_due_km'] === 20300 && $oil($ob)['remaining_km'] === 300, "20 000 km : alerte « 300 km restants » sur la nouvelle échéance (20 300 km)");

    $nb = addBus($tM, 'OIL-NEW', 1000);
    $ub = addBus($tM, 'OIL-OLD', 300000);
    $mb = addBus($tM, 'OIL-MID', 4600);
    $sb = addBus($tM, 'OIL-SOLD', 900000, 'sold');
    assertTest($oil($nb) === null, "Bus neuf (1 000 km, sans historique) : aucune alerte");
    $a = $oil($ub);
    assertTest($a !== null && $a['level'] === 'unknown' && $a['severity'] === 'info' && $a['last_service_km'] === null, "Bus à 300 000 km sans vidange enregistrée : alerte « historique inconnu »", json_encode($a));
    assertTest($oil($mb) !== null && $oil($mb)['level'] === 'unknown', "4 600 km sans historique : zone d'alerte (≥ 4 500) -> historique inconnu");
    assertTest($oil($sb) === null, "Un bus vendu est ignoré");
    $custom = (new FleetAlertService($tM, $today, 10000, 1000))->maintenanceAlerts();
    assertTest(pick($custom, 'oil_change', $ob) === null && pick($custom, 'oil_change', $mb) === null, "Intervalle personnalisé (10 000 km) pris en compte");
    $isoB = (new FleetAlertService($tB, $today))->maintenanceAlerts();
    assertTest(pick($isoB, 'oil_change', $ob) === null && pick($isoB, 'oil_change', $ub) === null, "Les alertes d'une entreprise ne fuient pas vers une autre");

    // ------------------------------------------------------------------ 6. Alertes de conformité
    echo "\n[6/9] Alertes d'assurance, de contrôle technique et de permis...\n";
    $tK  = makeCompany('Alertes conformité');
    $insK = new InsurancePolicyRepository($tK);
    $ctK  = new TechnicalInspectionRepository($tK);
    $alK  = new FleetAlertService($tK, $today);
    $polK = static fn (int $bus, string $n, string $expires, string $status = 'active'): int => $insK->create([
        'bus_id' => $bus, 'insurer' => 'CAAT', 'policy_number' => $n, 'starts_on' => (new DateTimeImmutable($expires))->modify('-365 days')->format('Y-m-d'), 'expires_on' => $expires, 'status' => $status,
    ]);
    $inspK = static fn (int $bus, string $inspected, string $due, string $result = 'passed'): int => $ctK->create([
        'bus_id' => $bus, 'inspected_on' => $inspected, 'next_due_on' => $due, 'result' => $result,
    ]);

    $k30 = addBus($tK, 'K-30');     $polK($k30, 'K30', $day(30));    $inspK($k30, $day(-100), $day(200));
    $k31 = addBus($tK, 'K-31');     $polK($k31, 'K31', $day(31));    $inspK($k31, $day(-100), $day(200));
    $k0  = addBus($tK, 'K-00');     $polK($k0, 'K00', $day(0));      $inspK($k0, $day(-100), $day(200));
    $kEx = addBus($tK, 'K-EX');     $polK($kEx, 'KEX', $day(-1));    $inspK($kEx, $day(-100), $day(200));
    $kNo = addBus($tK, 'K-NO');     $inspK($kNo, $day(-100), $day(200));
    $kCa = addBus($tK, 'K-CA');     $polK($kCa, 'KCA', $day(200), 'cancelled'); $inspK($kCa, $day(-100), $day(200));
    $kRe = addBus($tK, 'K-RENEW');  $polK($kRe, 'KR1', $day(-5));    $polK($kRe, 'KR2', $day(300)); $inspK($kRe, $day(-100), $day(200));
    addBus($tK, 'K-SOLD', 0, 'sold');

    $ins = $alK->insuranceAlerts();
    $a = pick($ins, 'insurance', $k30);
    assertTest($a !== null && $a['level'] === 'expiring' && $a['severity'] === 'warning' && $a['days_left'] === 30, "Assurance à J-30 : alerte « expire bientôt »", json_encode($a));
    assertTest(pick($ins, 'insurance', $k31) === null, "Assurance à J-31 : pas d'alerte");
    $a = pick($ins, 'insurance', $k0);
    assertTest($a !== null && $a['level'] === 'expiring' && $a['days_left'] === 0 && str_contains($a['message'], 'aujourd'), "Assurance qui expire aujourd'hui : alerte", json_encode($a));
    $a = pick($ins, 'insurance', $kEx);
    assertTest($a !== null && $a['level'] === 'expired' && $a['severity'] === 'critical' && $a['days_left'] === -1, "Assurance expirée hier : alerte critique", json_encode($a));
    $a = pick($ins, 'insurance', $kNo);
    assertTest($a !== null && $a['level'] === 'missing' && $a['severity'] === 'critical', "Bus sans assurance : alerte critique");
    assertTest(pick($ins, 'insurance', $kCa)['level'] === 'missing', "Police annulée seule : le bus est considéré sans assurance");
    assertTest(pick($ins, 'insurance', $kRe) === null, "Renouvellement : la police la plus lointaine fait foi (aucune alerte)");
    assertTest(count(array_filter($ins, static fn (array $x): bool => $x['label'] === 'K-SOLD')) === 0, "Bus vendu ignoré");

    $t10 = addBus($tK, 'T-10');  $polK($t10, 'T10', $day(200));  $inspK($t10, $day(-300), $day(10));
    $tEx = addBus($tK, 'T-EX');  $polK($tEx, 'TEX', $day(200));  $inspK($tEx, $day(-400), $day(-2));
    $tNo = addBus($tK, 'T-NO');  $polK($tNo, 'TNO', $day(200));
    $tFa = addBus($tK, 'T-FAIL'); $polK($tFa, 'TFA', $day(200)); $inspK($tFa, $day(-300), $day(100)); $inspK($tFa, $day(-5), $day(25), 'failed');
    $tFx = addBus($tK, 'T-FIXED'); $polK($tFx, 'TFX', $day(200)); $inspK($tFx, $day(-100), $day(2), 'failed'); $inspK($tFx, $day(-1), $day(365), 'passed');
    $cts = $alK->inspectionAlerts();
    $a = pick($cts, 'inspection', $t10);
    assertTest($a !== null && $a['level'] === 'expiring' && $a['days_left'] === 10, "Contrôle technique à J-10 : alerte", json_encode($a));
    assertTest(pick($cts, 'inspection', $tEx)['level'] === 'expired' && pick($cts, 'inspection', $tEx)['days_left'] === -2, "Contrôle technique expiré : alerte critique");
    assertTest(pick($cts, 'inspection', $tNo)['level'] === 'missing', "Bus sans contrôle technique : alerte critique");
    $a = pick($cts, 'inspection', $tFa);
    assertTest($a !== null && $a['level'] === 'failed' && $a['severity'] === 'critical', "Dernier contrôle en échec : non conforme", json_encode($a));
    assertTest(pick($cts, 'inspection', $tFx) === null, "Échec corrigé par un contrôle plus récent réussi : aucune alerte");

    $drs = [
        'J30'  => addDriver($tK, 'K-L30', $day(30)),
        'J31'  => addDriver($tK, 'K-L31', $day(31)),
        'EXP'  => addDriver($tK, 'K-LEX', $day(-3)),
        'LEFT' => addDriver($tK, 'K-LEFT', $day(-100), 'left'),
        'LEAVE' => addDriver($tK, 'K-LLEAVE', $day(5), 'on_leave'),
    ];
    $lic = $alK->licenseAlerts();
    assertTest(pick($lic, 'license', $drs['J30'])['level'] === 'expiring' && pick($lic, 'license', $drs['J30'])['days_left'] === 30, "Permis à J-30 : alerte");
    assertTest(pick($lic, 'license', $drs['J31']) === null, "Permis à J-31 : pas d'alerte");
    assertTest(pick($lic, 'license', $drs['EXP'])['level'] === 'expired' && pick($lic, 'license', $drs['EXP'])['severity'] === 'critical', "Permis expiré : alerte critique");
    assertTest(pick($lic, 'license', $drs['LEFT']) === null, "Chauffeur « parti » ignoré");
    assertTest(pick($lic, 'license', $drs['LEAVE']) !== null, "Chauffeur en congé : son permis est suivi");

    $all = $alK->all();
    $cnt = $alK->counts();
    assertTest($cnt['total'] === count($all) && $cnt['critical'] + $cnt['warning'] + $cnt['info'] === $cnt['total'], "counts() cohérent avec all()", json_encode($cnt));
    assertTest($all[0]['severity'] === 'critical' && end($all)['severity'] !== 'critical', "all() : les alertes critiques d'abord");
    $firstWarning = null;
    foreach ($all as $i => $x) {
        if ($x['severity'] !== 'critical') {
            $firstWarning = $i;
            break;
        }
    }
    assertTest($firstWarning !== null && count(array_filter(array_slice($all, $firstWarning), static fn (array $x): bool => $x['severity'] === 'critical')) === 0, "all() : aucune alerte critique après une alerte non critique");
    assertTest(count($alK->forBus($tNo)) === 1 && $alK->forBus($tNo)[0]['kind'] === 'inspection', "forBus() ne renvoie que les alertes du bus");
    assertTest(pick((new FleetAlertService($tB, $today))->complianceAlerts(), 'insurance', $kEx) === null, "Isolation : B ne voit pas les alertes de K");
    $future = (new FleetAlertService($tK, $day(10)))->insuranceAlerts();
    assertTest(pick($future, 'insurance', $k31)['level'] === 'expiring' && pick($future, 'insurance', $k31)['days_left'] === 21, "Jour de référence paramétrable (dans 10 jours : J-21)");

    // ------------------------------------------------------------------ 7. Incidents
    echo "\n[7/9] Incidents...\n";
    $drI = addDriver($tA, 'L6-DI1', '2040-01-01', 'active', $uA);
    $inc = ['type' => 'breakdown', 'severity' => 'major', 'occurred_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'description' => 'Panne de turbo sur la route de Sétif'];
    $e = rule(fn () => $incA->report($inc, $uA));
    assertTest(code($e) === 'INCIDENT_LINK_REQUIRED', "Incident sans départ, bus ni chauffeur refusé", code($e));
    $i1 = $incA->report($inc + ['bus_id' => $b3], $uA);
    $ir = $incA->findOrFail($i1);
    assertTest($ir['status'] === 'open' && (int) $ir['reported_by'] === $uA && (int) $ir['bus_id'] === $b3, "Incident déclaré sur un bus (statut open, déclarant enregistré)");
    $i2 = $incA->report(array_merge($inc, ['type' => 'delay', 'severity' => 'minor']) + ['departure_id' => $dZ], $uA);
    assertTest((int) $incA->findOrFail($i2)['bus_id'] === $b4, "Incident rattaché à un départ : le bus du départ est repris");
    foreach ([
        'type invalide'      => array_merge($inc, ['type' => 'x', 'bus_id' => $b3]),
        'gravité invalide'   => array_merge($inc, ['severity' => 'x', 'bus_id' => $b3]),
        'description vide'   => array_merge($inc, ['description' => ' ', 'bus_id' => $b3]),
        'date future'        => array_merge($inc, ['occurred_at' => gmdate('Y-m-d H:i:s', time() + 7200), 'bus_id' => $b3]),
        'date invalide'      => array_merge($inc, ['occurred_at' => 'hier', 'bus_id' => $b3]),
    ] as $label => $payload) {
        $e = rule(fn () => $incA->report($payload, $uA));
        assertTest(code($e) === 'INCIDENT_INVALID', "Incident refusé : {$label}", code($e));
    }
    assertTest(throws(fn () => $incA->report($inc + ['bus_id' => $busB], $uA), NotFoundException::class), "Incident sur le bus d'une autre entreprise : 404");
    assertTest(throws(fn () => $incA->report($inc + ['driver_id' => addDriver($tB, 'L6-DB2')], $uA), NotFoundException::class), "Incident sur le chauffeur d'une autre entreprise : 404");
    $depBid = (new DepartureRepository($tB))->createOneOff(network($tB), $d20, '08:00');
    assertTest(throws(fn () => $incA->report($inc + ['departure_id' => $depBid], $uA), NotFoundException::class), "Incident sur le départ d'une autre entreprise : 404");

    $e = rule(fn () => $incA->changeStatus($i1, 'closed'));
    assertTest(code($e) === 'INCIDENT_TRANSITION', "open -> closed refusé", code($e));
    $e = rule(fn () => $incA->changeStatus($i1, 'resolved'));
    assertTest(code($e) === 'INCIDENT_RESOLUTION_REQUIRED', "Résolution obligatoire pour « resolved »", code($e));
    $incA->changeStatus($i1, 'in_progress');
    $incA->changeStatus($i1, 'resolved', 'Turbo remplacé au garage');
    $ir = $incA->findOrFail($i1);
    assertTest($ir['status'] === 'resolved' && $ir['resolved_at'] !== null && $ir['resolution'] === 'Turbo remplacé au garage', "Incident résolu : date et résolution enregistrées");
    $incA->changeStatus($i1, 'in_progress');
    assertTest($incA->findOrFail($i1)['resolved_at'] === null && $incA->findOrFail($i1)['status'] === 'in_progress', "Réouverture : resolved_at effacé");
    $incA->changeStatus($i1, 'resolved', 'Réparé');
    $incA->changeStatus($i1, 'closed');
    $e = rule(fn () => $incA->update($i1, ['description' => 'x']));
    assertTest(code($e) === 'INCIDENT_LOCKED', "Incident clos : modification refusée", code($e));
    $e = rule(fn () => $incA->changeStatus($i1, 'in_progress'));
    assertTest(code($e) === 'INCIDENT_TRANSITION', "Incident clos : plus de changement de statut", code($e));
    $incA->update($i2, ['severity' => 'critical', 'description' => 'Retard important']);
    assertTest($incA->findOrFail($i2)['severity'] === 'critical' && (int) $incA->findOrFail($i2)['bus_id'] === $b4, "Modification de la gravité et de la description (liens inchangés)");

    $i3 = $incA->report($inc + ['driver_id' => $drI], $uA);
    assertTest($incA->search(['active' => 1])['total'] === 2, "search() : incidents ouverts ou en cours (2)");
    assertTest($incA->search(['status' => 'closed'])['total'] === 1 && $incA->search(['severity' => 'critical'])['total'] === 1, "search() : statut et gravité");
    assertTest($incA->search(['bus_id' => $b3])['total'] === 1 && $incA->search(['reported_by' => $uA])['total'] === 3, "search() : bus et déclarant");
    $oc = $incA->openCounts();
    assertTest($oc['total'] === 2 && $oc['critical'] === 1 && $oc['major'] === 1, "openCounts() : 1 critique, 1 majeur", json_encode($oc));
    assertTest($incA->driverIdOfUser($uA) === $drI && $incA->driverIdOfUser(999999999) === null, "driverIdOfUser() : chauffeur lié au compte (droits « _own »)");
    assertTest($incA->search(['driver_id' => $drI])['total'] === 1 && $incA->search(['driver_id' => $drI])['items'][0]['driver_name'] !== null, "search() : incidents d'un chauffeur");
    assertTest((new IncidentRepository($tB))->find($i1) === null, "L'entreprise B ne voit pas les incidents de A");

    // ------------------------------------------------------------------ 8. Documents
    echo "\n[8/9] Documents : stockage sécurisé...\n";
    $storage = sys_get_temp_dir() . '/l6_docs_' . bin2hex(random_bytes(4));
    $docs    = new DocumentService($tA, $storage);
    $docRepo = new DocumentRepository($tA);
    $tmp     = sys_get_temp_dir() . '/l6_src_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0700, true);
    $mk = static function (string $name, string $content) use ($tmp): string {
        $p = $tmp . '/' . $name;
        file_put_contents($p, $content);
        return $p;
    };
    $pdf  = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
    $png  = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $jpg  = (string) base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');

    $d1 = $docs->store($mk('carte.pdf', $pdf), 'Carte grise L6-001.pdf', 'bus', $b1, 'carte_grise', $uA);
    $dr1 = $docRepo->findOrFail($d1);
    $file = $storage . '/' . $tA->id() . '/' . $dr1['stored_name'];
    assertTest($d1 > 0 && is_file($file), "PDF enregistré dans <stockage>/<entreprise>/<nom aléatoire>");
    assertTest(preg_match('/^[a-f0-9]{32}\.pdf$/', $dr1['stored_name']) === 1 && $dr1['mime_type'] === 'application/pdf', "Nom de fichier aléatoire (32 hex + .pdf), type détecté sur le contenu");
    assertTest($dr1['sha256'] === hash('sha256', $pdf) && (int) $dr1['size_bytes'] === strlen($pdf), "Empreinte SHA-256 et taille enregistrées");
    assertTest($dr1['original_name'] === 'Carte grise L6-001.pdf' && (int) $dr1['bus_id'] === $b1 && $dr1['target_type'] === 'bus' && (int) $dr1['uploaded_by'] === $uA, "Métadonnées : nom d'origine, cible bus, déposant");
    assertTest((fileperms($file) & 0777) === 0640, "Fichier en 0640");
    $publicDir = Config::path('public');
    assertTest(!str_starts_with((string) realpath($file), (string) realpath($publicDir) . '/'), "Le fichier est hors du dossier public/");
    $info = $docs->open($d1);
    assertTest($info['path'] === $file && $info['mime_type'] === 'application/pdf' && $info['name'] === 'Carte grise L6-001.pdf' && $info['size'] === strlen($pdf), "open() : chemin, type, nom et taille pour l'envoi");
    assertTest($docs->verifyIntegrity($d1) === true, "verifyIntegrity() : fichier intact");

    $dPng = $docs->store($mk('photo.png', $png), 'photo.png', 'bus', $b1, 'photo', $uA);
    $dJpg = $docs->store($mk('scan.jpg', $jpg), 'scan.jpg', 'driver', $dr, 'permis', $uA);
    assertTest($docRepo->findOrFail($dPng)['mime_type'] === 'image/png' && $docRepo->findOrFail($dJpg)['mime_type'] === 'image/jpeg', "PNG et JPEG acceptés");

    $count = static fn (): int => count(glob($storage . '/' . $tA->id() . '/*') ?: []);
    $n0 = $count();
    foreach ([
        'texte déguisé en PDF'   => [$mk('faux.pdf', 'ceci est du texte'), 'DOCUMENT_MIME_REJECTED'],
        'script PHP en .jpg'     => [$mk('shell.jpg', '<?php system($_GET["c"]); ?>'), 'DOCUMENT_MIME_REJECTED'],
        'HTML en .png'           => [$mk('page.png', '<html><script>alert(1)</script></html>'), 'DOCUMENT_MIME_REJECTED'],
        'fichier vide'           => [$mk('vide.pdf', ''), 'DOCUMENT_FILE_INVALID'],
        'fichier inexistant'     => [$tmp . '/absent.pdf', 'DOCUMENT_FILE_INVALID'],
    ] as $label => [$path, $expected]) {
        $e = rule(fn () => $docs->store($path, basename($path), 'bus', $b1, 'autre', $uA));
        assertTest(code($e) === $expected, "Refusé : {$label}", code($e));
    }
    $small = new DocumentService($tA, $storage, 1024);
    $e = rule(fn () => $small->store($mk('gros.pdf', $pdf . str_repeat('A', 2000)), 'gros.pdf', 'bus', $b1, 'autre', $uA));
    assertTest(code($e) === 'DOCUMENT_TOO_LARGE', "Fichier au-dessus de la taille maximale refusé", code($e));
    $e = rule(fn () => $docs->store($mk('dup.pdf', $pdf), 'copie.pdf', 'bus', $b1, 'carte_grise', $uA));
    assertTest(code($e) === 'DOCUMENT_DUPLICATE', "Même fichier (même empreinte) sur la même cible refusé", code($e));
    $dOther = $docs->store($mk('dup2.pdf', $pdf), 'copie.pdf', 'bus', $b2, 'carte_grise', $uA);
    assertTest($dOther > 0, "Le même fichier peut être rattaché à un autre bus");
    $e = rule(fn () => $docs->store($mk('t.pdf', $pdf . "\n% autre"), 't.pdf', 'bus', $b1, 'zzz', $uA));
    assertTest(code($e) === 'DOCUMENT_TYPE_INVALID', "Type de document inconnu refusé", code($e));
    $e = rule(fn () => $docs->store($mk('t2.pdf', $pdf . "\n% autre2"), 't2.pdf', 'galaxie', 1, 'autre', $uA));
    assertTest(code($e) === 'DOCUMENT_TARGET_INVALID', "Type de cible inconnu refusé", code($e));
    $e = rule(fn () => $docs->store($mk('t3.pdf', $pdf . "\n% autre3"), 't3.pdf', 'bus', $b1, 'autre', $uA, true));
    assertTest(code($e) === 'DOCUMENT_FILE_INVALID', "Envoi HTTP : un fichier qui n'a pas été reçu par PHP est refusé", code($e));
    assertTest($count() === $n0 + 1, "Aucun fichier orphelin après les refus (seul le doublon sur un autre bus a été ajouté)", $count() . ' vs ' . ($n0 + 1));
    $n1 = $count();
    assertTest(throws(fn () => $docs->store($mk('t4.pdf', $pdf . "\n% autre4"), 't4.pdf', 'bus', $busB, 'autre', $uA), NotFoundException::class), "Cible d'une autre entreprise : 404");
    assertTest($count() === $n1, "Rien n'est écrit sur le disque quand la cible est refusée");

    $dTricky = $docs->store($mk('tricky.pdf', $pdf . "\n% tricky"), "../../etc/passwd\x00.pdf", 'company', null, 'contrat', $uA);
    $tr = $docRepo->findOrFail($dTricky);
    assertTest($tr['original_name'] === 'passwd .pdf' && str_starts_with((string) realpath($storage . '/' . $tA->id() . '/' . $tr['stored_name']), (string) realpath($storage) . '/'), "Nom d'origine nettoyé (sans chemin) ; le fichier reste dans le dossier de stockage");

    $targets = [
        'company'     => [null, 'contrat'],
        'policy'      => [$p1, 'assurance'],
        'inspection'  => [$c1, 'controle_technique'],
        'incident'    => [$i3, 'constat'],
        'maintenance' => [$m1, 'facture'],
    ];
    $k = 0;
    foreach ($targets as $type => [$tid, $dtype]) {
        $id = $docs->store($mk("x{$k}.pdf", $pdf . "\n% cible {$type}"), "{$type}.pdf", $type, $tid, $dtype, $uA);
        $k++;
        $r = row('documents', $id);
        $filled = count(array_filter([$r['bus_id'], $r['driver_id'], $r['policy_id'], $r['inspection_id'], $r['incident_id'], $r['maintenance_id']], static fn ($v) => $v !== null));
        assertTest($r['target_type'] === $type && $filled === ($type === 'company' ? 0 : 1), "Document « {$type} » : une seule cible renseignée");
    }
    assertTest(count($docRepo->forTarget('bus', $b1)) === 2 && count($docRepo->forTarget('driver', $dr)) === 1, "forTarget() : documents d'un bus et d'un chauffeur");
    assertTest($docRepo->search(['doc_type' => 'carte_grise'])['total'] === 2 && $docRepo->search(['q' => 'photo'])['total'] === 1, "search() : type de document et nom");

    file_put_contents($file, $pdf . ' ALTÉRÉ');
    assertTest($docs->verifyIntegrity($d1) === false, "verifyIntegrity() détecte un fichier modifié");

    $docs->delete($dPng);
    assertTest($docRepo->find($dPng) === null && is_file($storage . '/' . $tA->id() . '/' . $docRepo->all([], 'id DESC', 1)[0]['stored_name']) !== null, "Suppression logique du document");
    $stored = Database::selectOne('SELECT stored_name FROM documents WHERE id = ?', [$dPng])['stored_name'];
    assertTest(is_file($storage . '/' . $tA->id() . '/' . $stored), "Le fichier d'un document supprimé reste sur le disque");
    assertTest(throws(fn () => $docs->open($dPng), NotFoundException::class), "open() d'un document supprimé : 404");

    $docsB = new DocumentService($tB, $storage);
    assertTest(throws(fn () => $docsB->open($d1), NotFoundException::class) && throws(fn () => $docsB->verifyIntegrity($d1), NotFoundException::class), "L'entreprise B ne peut ni ouvrir ni vérifier les documents de A");
    assertTest((new DocumentRepository($tB))->find($d1) === null, "L'entreprise B ne voit pas les documents de A");

    if (is_dir($publicDir)) {
        $e = rule(fn () => new DocumentService($tA, $publicDir . '/uploads'));
        assertTest(code($e) === 'DOCUMENT_STORAGE_INVALID', "Un dossier de stockage dans public/ est refusé", code($e));
    } else {
        echo "  [IGNORÉ] dossier public/ introuvable : test du stockage interdit sauté\n";
    }

    // ------------------------------------------------------------------ 9. Conformité et affectation
    echo "\n[9/9] Contrôle de conformité à l'affectation (DepartureService avec documents exigés)...\n";
    $strict = new DepartureService($tA, true);
    $dc = addDriver($tA, 'L6-DC1');
    $dep9 = static fn (string $time): int => $deps->createOneOff($route, $day(40), $time);
    $okBus = addBus($tA, 'L6-C-OK');
    $e = rule(fn () => $strict->assignBus($dep9('06:00'), $okBus));
    assertTest(code($e) === 'BUS_INSURANCE_INVALID', "Bus sans assurance : affectation refusée", code($e));
    $insA->create(['bus_id' => $okBus, 'insurer' => 'CAAT', 'policy_number' => 'C-OK', 'starts_on' => $day(-30), 'expires_on' => $day(300)]);
    $e = rule(fn () => $strict->assignBus($dep9('07:00'), $okBus));
    assertTest(code($e) === 'BUS_INSPECTION_INVALID', "Assurance valide mais aucun contrôle technique : refusée", code($e));
    $ctA->create(['bus_id' => $okBus, 'inspected_on' => $day(-30), 'next_due_on' => $day(300), 'result' => 'passed']);
    $x = $dep9('08:00');
    $strict->assign($x, $okBus, $dc);
    assertTest(row('departures', $x)['status'] === 'assigned', "Assurance et contrôle technique valides : affectation complète acceptée");

    $shortBus = addBus($tA, 'L6-C-SHORT');
    $insA->create(['bus_id' => $shortBus, 'insurer' => 'CAAT', 'policy_number' => 'C-SH', 'starts_on' => $day(-300), 'expires_on' => $day(39)]);
    $ctA->create(['bus_id' => $shortBus, 'inspected_on' => $day(-30), 'next_due_on' => $day(300), 'result' => 'passed']);
    $e = rule(fn () => $strict->assignBus($dep9('09:00'), $shortBus));
    assertTest(code($e) === 'BUS_INSURANCE_INVALID', "Assurance qui expire avant le départ (J+39 pour un départ à J+40) : refusée", code($e));

    $failBus = addBus($tA, 'L6-C-FAIL');
    $insA->create(['bus_id' => $failBus, 'insurer' => 'CAAT', 'policy_number' => 'C-FA', 'starts_on' => $day(-30), 'expires_on' => $day(300)]);
    $ctA->create(['bus_id' => $failBus, 'inspected_on' => $day(-1), 'next_due_on' => $day(300), 'result' => 'failed']);
    $e = rule(fn () => $strict->assignBus($dep9('10:00'), $failBus));
    assertTest(code($e) === 'BUS_INSPECTION_INVALID', "Dernier contrôle technique en échec : affectation refusée", code($e));
    $ctA->create(['bus_id' => $failBus, 'inspected_on' => $day(0), 'next_due_on' => $day(300), 'result' => 'passed_with_remarks']);
    $strict->assignBus($dep9('11:00'), $failBus);
    assertTest(true, "Nouveau contrôle réussi : l'affectation passe");
    $expLic = addDriver($tA, 'L6-C-LIC', $day(35));
    $e = rule(fn () => $strict->assignDrivers($dep9('12:00'), $expLic));
    assertTest(code($e) === 'DRIVER_LICENSE_EXPIRED', "Permis qui expire avant le départ : affectation refusée", code($e));
    assertTest(pick((new FleetAlertService($tA, $today))->licenseAlerts(), 'license', $expLic) === null, "…alors que ce permis (J-35) n'est pas encore dans la fenêtre d'alerte J-30");
    assertTest(pick((new FleetAlertService($tA, $day(10)))->licenseAlerts(), 'license', $expLic)['level'] === 'expiring', "…il y entre dix jours plus tard (J-25)");
} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . get_class($e) . ' : ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

if (isset($storage) && is_dir($storage)) {
    foreach (glob($storage . '/*/*') ?: [] as $f) {
        @unlink($f);
    }
    foreach (glob($storage . '/*') ?: [] as $d) {
        @rmdir($d);
    }
    @rmdir($storage);
}
if (isset($tmp) && is_dir($tmp)) {
    foreach (glob($tmp . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
}

echo "\n=======================================================\n";
echo "Résultat Lot 6 - Etape 1 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Parc, conformité, maintenance, carburant, incidents, documents et alertes : couche données 100% VALIDÉE !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
