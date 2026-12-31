<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 5 - Etape 1 : couche données de l'exploitation (arrêts, lignes, services, départs, affectations).
 * Vérifie les repositories, les règles métier, les conflits bus / chauffeur (triggers + procédures de triggers.sql),
 * l'isolation entre entreprises et les transitions de statut. Crée deux entreprises de test (RC-L5-xxxxx).
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot5_repos.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ScheduleConflictException;
use App\Repositories\BusRepository;
use App\Repositories\DepartureRepository;
use App\Repositories\DriverRepository;
use App\Repositories\RouteRepository;
use App\Repositories\ServiceRepository;
use App\Repositories\StopRepository;
use App\Services\DepartureService;

echo "=== Tests Lot 5 - Etape 1 (exploitation : données et règles métier) ===\n\n";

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

/** Vrai si $fn lève une exception de la classe donnée. */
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
    $name = "Test Lot5 {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-L5-{$uniq}", "l5_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function setDelays(Tenant $t, int $busTurnaround, int $driverRest): void
{
    Database::execute('UPDATE companies SET bus_turnaround_min = ?, driver_min_rest_min = ? WHERE id = ?', [$busTurnaround, $driverRest, $t->id()]);
}

function addBus(Tenant $t, string $plate, string $status = 'active', bool $withDocs = true): int
{
    $id = (new BusRepository($t))->insert([
        'plate_number' => $plate, 'brand' => 'Mercedes', 'model' => 'Travego', 'seats' => 50,
        'fuel_type' => 'diesel', 'status' => $status,
    ]);
    if ($withDocs) {
        $today = new DateTimeImmutable('today');
        Database::execute(
            'INSERT INTO insurance_policies (company_id, bus_id, insurer, policy_number, starts_on, expires_on) VALUES (?, ?, ?, ?, ?, ?)',
            [$t->id(), $id, 'CAAT', "POL-{$plate}", $today->modify('-30 days')->format('Y-m-d'), $today->modify('+365 days')->format('Y-m-d')]
        );
        Database::execute(
            "INSERT INTO technical_inspections (company_id, bus_id, inspected_on, next_due_on, result) VALUES (?, ?, ?, ?, 'passed')",
            [$t->id(), $id, $today->modify('-30 days')->format('Y-m-d'), $today->modify('+300 days')->format('Y-m-d')]
        );
    }
    return $id;
}

function addDriver(Tenant $t, string $license, string $status = 'active', string $expires = '2035-01-01'): int
{
    return (new DriverRepository($t))->insert([
        'first_name' => 'Chauffeur', 'last_name' => $license, 'license_number' => $license,
        'license_expires_on' => $expires, 'status' => $status,
    ]);
}

/** @return array<string, mixed> */
function dep(Tenant $t, int $id): array
{
    return (new DepartureRepository($t))->findOrFail($id);
}

function crewOf(Tenant $t, int $depId): array
{
    $out = [];
    foreach ((new DepartureRepository($t))->crew($depId) as $c) {
        $out[(int) $c['driver_id']] = $c['duty'];
    }
    ksort($out);
    return $out;
}

try {
    $tA = makeCompany('A');
    $tB = makeCompany('B');

    $tz      = new DateTimeZone('Africa/Algiers');
    $monday  = (new DateTimeImmutable('today', $tz))->modify('+10 days');
    while ((int) $monday->format('N') !== 1) {
        $monday = $monday->modify('+1 day');
    }
    $mon = $monday->format('Y-m-d');
    $end = $monday->modify('+13 days')->format('Y-m-d');

    // ------------------------------------------------------------------ 1. Arrêts
    echo "[1/8] Arrêts...\n";
    $stops = new StopRepository($tA);
    $s1 = $stops->insert(['name' => 'Gare Routière Sétif', 'city' => 'Sétif', 'latitude' => 36.19, 'longitude' => 5.41]);
    $s2 = $stops->insert(['name' => 'Station Ain Oulmene', 'city' => 'Ain Oulmene']);
    $s3 = $stops->insert(['name' => 'Gare Routière Caroubier', 'city' => 'Alger']);
    $s4 = $stops->insert(['name' => 'Gare Routière Batna', 'city' => 'Batna']);
    $s5 = $stops->insert(['name' => 'Arrêt Inutilisé', 'city' => 'Sétif']);
    assertTest($stops->count() === 5, "5 arrêts créés pour l'entreprise A");

    assertTest($stops->findByNameCity('Gare Routière Sétif', 'Sétif') !== null, "findByNameCity() retrouve un arrêt existant");
    assertTest($stops->findByNameCity('Gare Routière Sétif', 'Sétif', $s1) === null, "findByNameCity() avec excludeId ignore l'arrêt lui-même");
    assertTest(throws(fn () => $stops->insert(['name' => 'Gare Routière Sétif', 'city' => 'Sétif']), PDOException::class), "Doublon (nom + ville) refusé par la base");
    $sB = (new StopRepository($tB))->insert(['name' => 'Gare Routière Sétif', 'city' => 'Sétif']);
    assertTest($sB > 0, "Le même arrêt peut exister dans une autre entreprise");
    assertTest((new StopRepository($tB))->find($s1) === null, "L'entreprise B ne voit pas les arrêts de A");

    $r = $stops->search(['q' => 'Gare']);
    assertTest($r['total'] === 3, "search() : « Gare » trouve 3 arrêts", 'total=' . $r['total']);
    $r = $stops->search(['city' => 'Sétif']);
    assertTest($r['total'] === 2, "search() : filtre par ville");
    $r = $stops->search(['q' => '%']);
    assertTest($r['total'] === 0, "search() : le caractère % est échappé");
    $r = $stops->search([], 1, 2);
    assertTest(count($r['items']) === 2 && $r['pages'] === 3, "search() : pagination (5 arrêts, 2 par page, 3 pages)");

    // ------------------------------------------------------------------ 2. Lignes
    echo "\n[2/8] Lignes et itinéraires...\n";
    $routes = new RouteRepository($tA);
    $l1 = $routes->create(['code' => 'L1', 'name' => 'Sétif - Alger', 'distance_km' => '300.00', 'duration_min' => 240, 'status' => 'active']);
    assertTest($routes->findOrFail($l1)['status'] === 'draft', "Une ligne naît toujours en brouillon, même si 'active' est demandé");
    assertTest(throws(fn () => $routes->create(['code' => 'L1', 'name' => 'Doublon', 'distance_km' => 10, 'duration_min' => 10]), PDOException::class), "Code de ligne en double refusé");
    assertTest($routes->findByCode('L1') !== null && $routes->findByCode('L1', $l1) === null, "findByCode() avec excludeId");

    $e = rule(fn () => $routes->update($l1, ['status' => 'active']));
    assertTest(code($e) === 'ROUTE_NEEDS_STOPS', "Activer une ligne sans arrêts est refusé", code($e));

    $bad = [
        'un seul arrêt'                => [[$s1, 0, 0]],
        'premier arrêt non nul'        => [[$s1, 5, 0], [$s2, 60, 80]],
        'délais décroissants'          => [[$s1, 0, 0], [$s2, 100, 80], [$s3, 60, 200]],
        'distances décroissantes'      => [[$s1, 0, 0], [$s2, 60, 100], [$s3, 120, 50]],
        'même arrêt deux fois de suite' => [[$s1, 0, 0], [$s1, 30, 40]],
        'dernier arrêt hors durée'     => [[$s1, 0, 0], [$s2, 999, 100]],
        'dernier arrêt hors distance'  => [[$s1, 0, 0], [$s2, 100, 999]],
        'arrêt inexistant'             => [[$s1, 0, 0], [999999999, 60, 80]],
        'arrêt d\'une autre entreprise' => [[$s1, 0, 0], [$sB, 60, 80]],
    ];
    foreach ($bad as $label => $spec) {
        $payload = array_map(static fn (array $r): array => ['stop_id' => $r[0], 'offset_minutes' => $r[1], 'distance_from_start_km' => $r[2]], $spec);
        $e = rule(fn () => $routes->replaceStops($l1, $payload));
        assertTest(code($e) === 'ROUTE_STOPS_INVALID', "Itinéraire refusé : {$label}", code($e));
    }
    assertTest($routes->stopCount($l1) === 0, "Aucun arrêt enregistré après ces refus");

    $routes->replaceStops($l1, [
        ['stop_id' => $s1, 'offset_minutes' => 0,   'distance_from_start_km' => 0],
        ['stop_id' => $s2, 'offset_minutes' => 60,  'distance_from_start_km' => '80.5'],
        ['stop_id' => $s3, 'offset_minutes' => 240, 'distance_from_start_km' => 300],
    ]);
    $list = $routes->stops($l1);
    assertTest(count($list) === 3 && $list[0]['name'] === 'Gare Routière Sétif' && (int) $list[2]['stop_id'] === $s3 && (int) $list[1]['stop_order'] === 2, "Itinéraire valide enregistré dans l'ordre");

    $routes->replaceStops($l1, [
        ['stop_id' => $s1, 'offset_minutes' => 0,   'distance_from_start_km' => 0],
        ['stop_id' => $s2, 'offset_minutes' => 60,  'distance_from_start_km' => 80],
        ['stop_id' => $s3, 'offset_minutes' => 240, 'distance_from_start_km' => 300],
    ]);
    assertTest($routes->stopCount($l1) === 3, "replaceStops() remplace l'itinéraire sans doublon");

    $l2 = $routes->create(['code' => 'L2', 'name' => 'Boucle Sétif', 'distance_km' => 100, 'duration_min' => 120]);
    $routes->replaceStops($l2, [
        ['stop_id' => $s1, 'offset_minutes' => 0,   'distance_from_start_km' => 0],
        ['stop_id' => $s2, 'offset_minutes' => 50,  'distance_from_start_km' => 50],
        ['stop_id' => $s1, 'offset_minutes' => 100, 'distance_from_start_km' => 100],
    ]);
    assertTest($routes->stopCount($l2) === 3, "Une ligne en boucle (même arrêt au début et à la fin) est acceptée");

    assertTest($routes->update($l1, ['status' => 'active']) >= 0 && $routes->findOrFail($l1)['status'] === 'active', "Ligne L1 activée (3 arrêts)");
    $routes->update($l2, ['status' => 'active']);
    $e = rule(fn () => $routes->update($l1, ['distance_km' => 200]));
    assertTest(code($e) === 'ROUTE_METRICS_TOO_SHORT', "Réduire la distance sous celle du dernier arrêt est refusé", code($e));
    $r = $routes->search(['status' => 'active', 'q' => 'Alger']);
    assertTest($r['total'] === 1 && (int) $r['items'][0]['stops_count'] === 3, "search() lignes : filtre et stops_count");

    assertTest($stops->usageCount($s1) === 2 && $stops->usageCount($s5) === 0, "usageCount() : s1 sert 2 lignes, s5 aucune");
    $e = rule(fn () => $stops->delete($s1));
    assertTest(code($e) === 'STOP_IN_USE', "Supprimer un arrêt desservi par une ligne est refusé", code($e));
    assertTest($stops->delete($s5) === true && $stops->find($s5) === null, "Un arrêt inutilisé se supprime (suppression logique)");
    assertTest($stops->insert(['name' => 'Arrêt Inutilisé', 'city' => 'Sétif']) > 0, "Le nom d'un arrêt supprimé est réutilisable");

    $routesB = new RouteRepository($tB);
    assertTest($routesB->find($l1) === null, "L'entreprise B ne voit pas les lignes de A");
    assertTest(throws(fn () => $routesB->replaceStops($l1, []), NotFoundException::class), "B ne peut pas modifier l'itinéraire d'une ligne de A (404)");

    // ------------------------------------------------------------------ 3. Services
    echo "\n[3/8] Services (horaires récurrents)...\n";
    $services = new ServiceRepository($tA);
    $svc = $services->create(['route_id' => $l1, 'name' => 'Matin', 'departure_time' => '08:00', 'valid_from' => $mon], [1, 3, 5]);
    $row = $services->findWithDays($svc);
    assertTest($row['days'] === [1, 3, 5] && $row['departure_time'] === '08:00:00' && (int) $row['is_active'] === 1, "Service créé avec ses jours (lundi, mercredi, vendredi)");

    $base = ['route_id' => $l1, 'name' => 'X', 'departure_time' => '08:00', 'valid_from' => $mon];
    $cases = [
        'aucun jour'          => [$base, []],
        'jour 8'              => [$base, [8]],
        'heure invalide'      => [array_merge($base, ['departure_time' => '25:00']), [1]],
        'fin avant début'     => [array_merge($base, ['valid_to' => '2020-01-01']), [1]],
        'date de début vide'  => [array_merge($base, ['valid_from' => '']), [1]],
        'nom vide'            => [array_merge($base, ['name' => ' ']), [1]],
    ];
    foreach ($cases as $label => [$data, $days]) {
        $e = rule(fn () => $services->create($data, $days));
        assertTest(code($e) === 'SERVICE_INVALID', "Service refusé : {$label}", code($e));
    }
    assertTest(throws(fn () => (new ServiceRepository($tB))->create($base, [1]), NotFoundException::class), "Service sur une ligne d'une autre entreprise refusé (404)");
    assertTest($services->count() === 1, "Aucun service parasite créé");

    $services->updateService($svc, ['name' => 'Matin express'], [2, 4]);
    assertTest($services->findWithDays($svc)['days'] === [2, 4] && $services->findOrFail($svc)['name'] === 'Matin express', "Modification du nom et remplacement des jours");
    $services->updateService($svc, [], [1, 3, 5]);
    $e = rule(fn () => $services->updateService($svc, ['route_id' => $l2]));
    assertTest(code($e) === 'SERVICE_ROUTE_LOCKED', "La ligne d'un service ne peut pas changer", code($e));
    $r = $services->search(['route_id' => $l1]);
    assertTest($r['total'] === 1 && $r['items'][0]['weekdays'] === '1,3,5' && $r['items'][0]['route_code'] === 'L1', "search() services : ligne et jours");

    // ------------------------------------------------------------------ 4. Départs : création et génération
    echo "\n[4/8] Départs : création ponctuelle et génération depuis un service...\n";
    $deps = new DepartureRepository($tA);
    $l3   = $routes->create(['code' => 'L3', 'name' => 'Brouillon', 'distance_km' => 50, 'duration_min' => 60]);
    $e = rule(fn () => $deps->createOneOff($l3, $mon, '08:00'));
    assertTest(code($e) === 'ROUTE_NOT_ACTIVE', "Départ sur une ligne en brouillon refusé", code($e));
    $e = rule(fn () => $deps->createOneOff($l1, '2026-02-30', '08:00'));
    assertTest(code($e) === 'DEPARTURE_INVALID_DATE', "Date inexistante refusée", code($e));

    $x1 = $deps->createOneOff($l1, $mon, '08:00', null, 'Départ ponctuel');
    $d  = dep($tA, $x1);
    assertTest($d['scheduled_departure_at'] === "{$mon} 07:00:00" && $d['scheduled_arrival_at'] === "{$mon} 11:00:00", "08:00 locale = 07:00 UTC ; arrivée +240 min (11:00 UTC)", $d['scheduled_departure_at'] . ' -> ' . $d['scheduled_arrival_at']);
    assertTest($d['status'] === 'planned' && $d['bus_id'] === null && $d['service_id'] === null, "Départ ponctuel : planifié, sans bus ni service");

    $gen = $deps->generateFromService($svc, $mon, $end);
    assertTest($gen['created'] === 6 && $gen['skipped'] === 0 && $gen['dates'][0] === $mon, "Génération sur 14 jours : 6 départs (lundi, mercredi, vendredi x2)", json_encode($gen));
    $gen2 = $deps->generateFromService($svc, $mon, $end);
    assertTest($gen2['created'] === 0 && $gen2['skipped'] === 6, "Relancer la génération ne crée aucun doublon");
    $e = rule(fn () => $deps->generateFromService($svc, $mon, $monday->modify('+200 days')->format('Y-m-d')));
    assertTest(code($e) === 'GENERATION_RANGE', "Période de génération limitée à 92 jours", code($e));
    $e = rule(fn () => $deps->generateFromService($svc, $end, $mon));
    assertTest(code($e) === 'GENERATION_RANGE', "Dates inversées refusées", code($e));
    $services->updateService($svc, ['is_active' => 0]);
    $e = rule(fn () => $deps->generateFromService($svc, $mon, $end));
    assertTest(code($e) === 'SERVICE_INACTIVE', "Service inactif : génération refusée", code($e));
    $services->updateService($svc, ['is_active' => 1]);

    $r = $deps->search(['date_from' => $mon, 'date_to' => $end]);
    assertTest($r['total'] === 7, "search() par période : 6 générés + 1 ponctuel", 'total=' . $r['total']);
    $r = $deps->search(['date_from' => $mon, 'date_to' => $mon, 'unassigned' => 1]);
    assertTest($r['total'] === 2 && $r['items'][0]['route_code'] === 'L1', "search() : départs non affectés du lundi (2) avec code de ligne");
    $r = $deps->search(['status' => 'cancelled']);
    assertTest($r['total'] === 0, "search() par statut");
    $det = $deps->findDetailed($x1);
    assertTest($det['route']['code'] === 'L1' && $det['bus'] === null && $det['crew'] === [], "findDetailed() : ligne, bus (null), équipage (vide)");
    assertTest((new DepartureRepository($tB))->find($x1) === null, "L'entreprise B ne voit pas les départs de A");

    // ------------------------------------------------------------------ 5. Affectations
    echo "\n[5/8] Affectation du bus et des chauffeurs...\n";
    $svcA = new DepartureService($tA);
    $b1 = addBus($tA, 'AF-001');
    $b2 = addBus($tA, 'AF-002');
    $b3 = addBus($tA, 'AF-003', 'active', false);      // sans assurance ni contrôle technique
    $b4 = addBus($tA, 'AF-004', 'maintenance');
    $b7 = addBus($tA, 'AF-007');
    $d1 = addDriver($tA, 'D5-001');
    $d2 = addDriver($tA, 'D5-002');
    $d3 = addDriver($tA, 'D5-003');
    $d4 = addDriver($tA, 'D5-004', 'on_leave');
    $d5 = addDriver($tA, 'D5-005', 'active', '2020-01-01');
    $d6 = addDriver($tA, 'D5-006');

    $x2 = $deps->createOneOff($l1, $mon, '09:00');   // chevauche x1 (08:00 - 12:00)
    $x3 = $deps->createOneOff($l1, $mon, '14:00');
    $x4 = $deps->createOneOff($l1, $mon, '12:15');   // 15 min après la fin de x1

    $svcA->assignBus($x1, $b1);
    assertTest((int) dep($tA, $x1)['bus_id'] === $b1, "Bus B1 affecté au départ x1");
    $e = rule(fn () => $svcA->assignBus($x2, $b1));
    assertTest(code($e) === 'BUS_OVERLAP' && dep($tA, $x2)['bus_id'] === null, "Même bus sur un créneau qui chevauche : BUS_OVERLAP, rien d'écrit", code($e));
    $e = rule(fn () => $svcA->assignBus($x2, $b3));
    assertTest(code($e) === 'BUS_INSURANCE_INVALID', "Bus sans assurance valide refusé", code($e));
    $e = rule(fn () => $svcA->assignBus($x2, $b4));
    assertTest(code($e) === 'BUS_NOT_AVAILABLE', "Bus en maintenance (statut) refusé", code($e));
    (new DepartureService($tA, false))->assignBus($x2, $b3);
    assertTest((int) dep($tA, $x2)['bus_id'] === $b3, "Avec le contrôle des documents désactivé, B3 est accepté");
    $svcA->unassign($x2);
    assertTest(dep($tA, $x2)['bus_id'] === null, "unassign() retire le bus");

    $svcA->assignDrivers($x1, $d1, [$d2]);
    assertTest(crewOf($tA, $x1) === [$d1 => 'primary', $d2 => 'relief'], "Équipage de x1 : D1 principal, D2 renfort");
    $e = rule(fn () => $svcA->assignDrivers($x2, $d1));
    assertTest(code($e) === 'DRIVER_OVERLAP', "Chauffeur déjà pris sur le créneau : DRIVER_OVERLAP", code($e));
    $e = rule(fn () => $svcA->assignDrivers($x2, $d3, [$d2]));
    assertTest(code($e) === 'DRIVER_OVERLAP' && crewOf($tA, $x2) === [], "Un renfort déjà pris refuse aussi, et rien n'est écrit", code($e));
    $e = rule(fn () => $svcA->assignDrivers($x2, $d4));
    assertTest(code($e) === 'DRIVER_NOT_AVAILABLE', "Chauffeur en congé refusé", code($e));
    $e = rule(fn () => $svcA->assignDrivers($x2, $d5));
    assertTest(code($e) === 'DRIVER_LICENSE_EXPIRED', "Permis expiré refusé", code($e));
    $e = rule(fn () => $svcA->assignDrivers($x2, $d3, [$d3]));
    assertTest(code($e) === 'DRIVER_DUPLICATE', "Principal et renfort identiques refusés", code($e));
    $svcA->assignDrivers($x2, $d3);
    assertTest(crewOf($tA, $x2) === [$d3 => 'primary'], "D3 principal sur x2");

    $e = rule(fn () => $svcA->confirm($x2));
    assertTest(code($e) === 'BUS_REQUIRED', "Confirmer sans bus refusé", code($e));
    $svcA->confirm($x1);
    assertTest(dep($tA, $x1)['status'] === 'assigned', "x1 confirmé : statut assigned");
    $svcA->confirm($x1);
    assertTest(dep($tA, $x1)['status'] === 'assigned', "confirm() répété : sans effet");

    $e = rule(fn () => $svcA->assignDrivers($x1, $d6));
    assertTest(code($e) === 'PRIMARY_DRIVER_LOCKED', "Changer le principal d'un départ affecté refusé", code($e));
    $svcA->assignDrivers($x1, $d1, [$d6]);
    assertTest(crewOf($tA, $x1) === [$d1 => 'primary', $d6 => 'relief'], "Le renfort peut changer sur un départ affecté (D2 remplacé par D6)");

    echo "\n[6/8] Délais de rotation, repos, absences, maintenance...\n";
    setDelays($tA, 30, 0);
    $e = rule(fn () => $svcA->assignBus($x4, $b1));
    assertTest(code($e) === 'BUS_OVERLAP', "Rotation de 30 min : x4 démarre 15 min après x1 -> refusé", code($e));
    setDelays($tA, 10, 0);
    $svcA->assignBus($x4, $b1);
    assertTest((int) dep($tA, $x4)['bus_id'] === $b1, "Rotation de 10 min : x4 accepté (15 min d'écart)");
    setDelays($tA, 0, 60);
    $e = rule(fn () => $svcA->assignDrivers($x4, $d1));
    assertTest(code($e) === 'DRIVER_OVERLAP', "Repos de 60 min : D1 ne peut pas enchaîner x1 puis x4", code($e));
    setDelays($tA, 0, 0);
    $svcA->assignDrivers($x4, $d1);
    assertTest(crewOf($tA, $x4) === [$d1 => 'primary'], "Sans repos minimal, D1 enchaîne x1 puis x4");

    [$absStart, $absEnd] = $deps->window($mon, '13:00', 600);
    Database::execute(
        "INSERT INTO driver_absences (company_id, driver_id, absence_type, starts_at, ends_at) VALUES (?, ?, 'sick', ?, ?)",
        [$tA->id(), $d3, $absStart, $absEnd]
    );
    $e = rule(fn () => $svcA->assignDrivers($x3, $d3));
    assertTest(code($e) === 'DRIVER_ABSENT', "Chauffeur absent sur le créneau refusé", code($e));
    Database::execute(
        "INSERT INTO maintenance_records (company_id, bus_id, maintenance_type, starts_at, ends_at, blocks_bus, status) VALUES (?, ?, 'preventive', ?, ?, 1, 'planned')",
        [$tA->id(), $b2, $absStart, $absEnd]
    );
    $e = rule(fn () => $svcA->assignBus($x3, $b2));
    assertTest(code($e) === 'BUS_IN_MAINTENANCE', "Bus immobilisé par une maintenance refusé", code($e));

    echo "\n[7/8] Affectation complète, désaffectation, replanification, annulation...\n";
    $svcA->assign($x3, $b7, $d2);
    $d = dep($tA, $x3);
    assertTest($d['status'] === 'assigned' && (int) $d['bus_id'] === $b7 && crewOf($tA, $x3) === [$d2 => 'primary'], "assign() : bus + principal, statut assigned");
    $svcA->assign($x3, $b7, $d6, [$d2]);
    assertTest(crewOf($tA, $x3) === [$d2 => 'relief', $d6 => 'primary'] && dep($tA, $x3)['status'] === 'assigned', "assign() sur un départ déjà affecté : remplacement de l'équipage");
    $e = rule(fn () => $svcA->assign($x2, $b7, $d1));
    assertTest(code($e) === 'DRIVER_OVERLAP' || code($e) === 'BUS_OVERLAP', "assign() conflictuel refusé", code($e));
    assertTest(dep($tA, $x2)['bus_id'] === null && crewOf($tA, $x2) === [$d3 => 'primary'], "assign() échoué : annulation complète (x2 inchangé)");

    $svcA->unassign($x3);
    $d = dep($tA, $x3);
    assertTest($d['status'] === 'planned' && $d['bus_id'] === null && crewOf($tA, $x3) === [], "unassign() : planned, sans bus ni équipage");

    $e = rule(fn () => $svcA->reschedule($x4, $mon, '07:00'));
    assertTest(code($e) === 'BUS_OVERLAP' && dep($tA, $x4)['scheduled_departure_at'] === "{$mon} 11:15:00", "Replanifier x4 sur le créneau de x1 : refusé, horaires inchangés", code($e));
    $svcA->reschedule($x4, $mon, '18:00');
    assertTest(dep($tA, $x4)['scheduled_departure_at'] === "{$mon} 17:00:00", "Replanification acceptée (18:00 locale = 17:00 UTC)");

    $deps->cancel($x1, 'Panne de moteur');
    $d = dep($tA, $x1);
    assertTest($d['status'] === 'cancelled' && str_contains((string) $d['notes'], 'Panne de moteur'), "Départ annulé avec motif dans les notes");
    $x5 = $deps->createOneOff($l1, $mon, '07:00');
    $svcA->assignBus($x5, $b1);
    assertTest((int) dep($tA, $x5)['bus_id'] === $b1, "Un départ annulé libère le bus : x5 (7h-11h) peut prendre B1");
    $e = rule(fn () => $svcA->assignBus($x1, $b2));
    assertTest(code($e) === 'DEPARTURE_STATE', "Départ annulé : affectation refusée", code($e));

    echo "\n[8/8] Cycle de vie, suppressions et isolation...\n";
    $svcA->assign($x3, $b7, $d2);
    $deps->start($x3);
    assertTest(dep($tA, $x3)['status'] === 'in_progress' && dep($tA, $x3)['actual_departure_at'] !== null, "start() : départ en cours avec heure réelle");
    $e = rule(fn () => $svcA->assignBus($x3, $b1));
    assertTest(code($e) === 'DEPARTURE_STATE', "Départ en cours : affectation figée", code($e));
    $e = rule(fn () => $deps->complete($x3, 51));
    assertTest(code($e) === 'CAPACITY_EXCEEDED', "51 passagers dans un bus de 50 places refusé", code($e));
    $deps->complete($x3, 42);
    $d = dep($tA, $x3);
    assertTest($d['status'] === 'completed' && (int) $d['passengers_count'] === 42, "complete() : terminé avec 42 passagers");
    $e = rule(fn () => $deps->cancel($x3));
    assertTest(code($e) === 'DEPARTURE_STATE', "Un départ terminé ne s'annule pas", code($e));
    $e = rule(fn () => $deps->delete($x3));
    assertTest(code($e) === 'DEPARTURE_STATE', "Un départ terminé ne se supprime pas", code($e));

    $sqlError = null;
    try {
        Database::execute('DELETE FROM departure_drivers WHERE company_id = ? AND departure_id = ?', [$tA->id(), $x3]);
    } catch (Throwable $ex) {
        $sqlError = ScheduleConflictException::tryFrom($ex);
    }
    assertTest($sqlError !== null && $sqlError->ruleCode() === 'DEPARTURE_COMPLETED_LOCKED', "Trigger SQL (équipage d'un départ terminé verrouillé) traduit en ScheduleConflictException");

    $e = rule(fn () => $deps->start($x2));
    assertTest(code($e) === 'DEPARTURE_STATE', "Un départ non affecté ne démarre pas", code($e));
    assertTest($deps->delete($x2) === true && $deps->find($x2) === null, "Un départ planifié se supprime (suppression logique)");

    $e = rule(fn () => $routes->delete($l1));
    assertTest(code($e) === 'ROUTE_IN_USE', "Supprimer une ligne qui a des services et des départs en cours est refusé", code($e));
    assertTest($routes->delete($l3) === true, "Une ligne sans service ni départ se supprime");

    $svcB = new DepartureService($tB);
    $busB = addBus($tB, 'BB-001');
    assertTest(throws(fn () => $svcB->assignBus($x4, $busB), NotFoundException::class), "B ne peut pas affecter un départ de A (404)");
    assertTest(throws(fn () => $svcA->assignBus($x4, $busB), NotFoundException::class), "A ne peut pas utiliser le bus de B (404)");
    assertTest(throws(fn () => $svcA->assignDrivers($x4, addDriver($tB, 'DB-001')), NotFoundException::class), "A ne peut pas utiliser un chauffeur de B (404)");
    assertTest((int) dep($tA, $x4)['bus_id'] === $b1, "Les tentatives inter-entreprises n'ont rien modifié");
} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . get_class($e) . ' : ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

echo "\n=======================================================\n";
echo "Résultat Lot 5 - Etape 1 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Exploitation (arrêts, lignes, services, départs, affectations) : couche données 100% VALIDÉE !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
