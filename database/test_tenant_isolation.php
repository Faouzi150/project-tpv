<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\NotFoundException;
use App\Repositories\BusRepository;

echo "=== Démarrage des tests d'isolation Multi-Entreprises (TenantRepository) ===\n\n";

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

try {
    $c1 = Database::selectOne("SELECT id, name FROM companies WHERE registration_no = '00190001'");
    $c2 = Database::selectOne("SELECT id, name FROM companies WHERE registration_no = '00160002'");

    if ($c1 === null || $c2 === null) {
        fwrite(STDERR, "Erreur : Exécutez d'abord 'database/seed_demo_data.php'.\n");
        exit(1);
    }

    $tenantA = new Tenant((int) $c1['id'], (string) $c1['name']);
    $tenantB = new Tenant((int) $c2['id'], (string) $c2['name']);

    echo "Tenant A : ID {$tenantA->id()} ({$tenantA->name()})\n";
    echo "Tenant B : ID {$tenantB->id()} ({$tenantB->name()})\n\n";

    Tenant::setCurrent($tenantA);
    $repoA = new BusRepository($tenantA);

    $testPlate = 'TEST-' . random_int(1000, 9999);
    $busId = $repoA->insert([
        'plate_number'     => $testPlate,
        'fleet_number'     => 'TEST-BUS',
        'brand'            => 'Scania',
        'model'            => 'Touring',
        'manufacture_year' => 2024,
        'seats'            => 55,
        'fuel_type'        => 'diesel',
        'status'           => 'active',
    ]);

    assertTest($busId > 0, "Tenant A insère un bus (ID : {$busId}, Plaque : {$testPlate})");

    $rawBus = Database::selectOne("SELECT company_id, plate_number FROM buses WHERE id = ?", [$busId]);
    assertTest((int) $rawBus['company_id'] === $tenantA->id(), "Le bus a bien été forcé avec company_id = {$tenantA->id()}");

    Tenant::setCurrent($tenantB);
    $repoB = new BusRepository($tenantB);

    $foundByB = $repoB->find($busId);
    assertTest($foundByB === null, "Tenant B appelle find({$busId}) -> retourne NULL (aucune fuite)");

    $caught404 = false;
    try {
        $repoB->findOrFail($busId);
    } catch (NotFoundException) {
        $caught404 = true;
    }
    assertTest($caught404, "Tenant B appelle findOrFail({$busId}) -> lève NotFoundException (404)");

    $updateBlocked = false;
    try {
        $repoB->update($busId, ['brand' => 'HackedByB']);
    } catch (NotFoundException) {
        $updateBlocked = true;
    }
    assertTest($updateBlocked, "Tenant B tente d'UPDATE le bus de Tenant A -> bloqué par NotFoundException");

    $rawBusAfter = Database::selectOne("SELECT brand FROM buses WHERE id = ?", [$busId]);
    assertTest($rawBusAfter['brand'] === 'Scania', "La marque du bus est restée intacte ('Scania')");

    $deleteBlocked = false;
    try {
        $repoB->delete($busId);
    } catch (NotFoundException) {
        $deleteBlocked = true;
    }
    assertTest($deleteBlocked, "Tenant B tente de DELETE le bus de Tenant A -> bloqué par NotFoundException");

    $listB = $repoB->all();
    $leakInList = false;
    foreach ($listB as $b) {
        if ($b['id'] === $busId) {
            $leakInList = true;
            break;
        }
    }
    assertTest(!$leakInList, "La liste all() de Tenant B ne contient aucun enregistrement appartenant à Tenant A");

    Tenant::setCurrent($tenantA);
    $deleted = $repoA->delete($busId);
    assertTest($deleted, "Tenant A supprime logiquement son propre bus");

    $softDeletedInDb = Database::selectOne("SELECT deleted_at FROM buses WHERE id = ?", [$busId]);
    assertTest(!empty($softDeletedInDb['deleted_at']), "Le bus possède bien deleted_at renseigné en base (soft-delete)");

    $foundAfterDelete = $repoA->find($busId);
    assertTest($foundAfterDelete === null, "Tenant A ne voit plus le bus supprimé via find() (deleted_at IS NULL)");

} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

echo "\n=======================================================\n";
echo "Résultat : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> L'isolation multi-entreprises (TenantRepository) est 100% VALIDÉE !\n";
} else {
    echo ">> ATTENTION : Des tests d'isolation ont échoué.\n";
    exit(1);
}
