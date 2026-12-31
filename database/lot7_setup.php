<?php

declare(strict_types=1);

/**
 * Mise en place Lot 7 (Partie 1) — Finances : liaison automatique carburant / maintenance.
 *
 * Aucun changement de schéma (database/schema.sql est inchangé) : ce script est idempotent et
 * réparable à volonté. Pour chaque entreprise existante, il :
 *   1. vérifie que les moyens de paiement « cash » et « other » existent (table globale) ;
 *   2. complète les 8 catégories financières système si l'activation ne les avait pas créées
 *      (miroir de AdminController::DEFAULT_FINANCIAL_CATEGORIES, INSERT IGNORE) ;
 *   3. rattache les pleins et maintenances terminées déjà enregistrés à leur transaction de
 *      dépense (FinanceSyncService::backfill), l'auteur étant le plus ancien utilisateur actif
 *      de l'entreprise — la liaison automatique prend le relais pour toutes les écritures suivantes.
 *
 * Usage (MAMP) :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/lot7_setup.php [--dry-run]
 * --dry-run : affiche ce qui serait fait, sans rien écrire.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Tenant;
use App\Services\FinanceSyncService;

$dryRun = in_array('--dry-run', $argv ?? [], true);

// Miroir de AdminController::DEFAULT_FINANCIAL_CATEGORIES (activation d'entreprise).
$defaultCategories = [
    ['type' => 'income',  'name' => 'Billetterie'],
    ['type' => 'income',  'name' => 'Location / Affrètement'],
    ['type' => 'income',  'name' => 'Autres recettes'],
    ['type' => 'expense', 'name' => 'Carburant'],
    ['type' => 'expense', 'name' => 'Entretien & Réparations'],
    ['type' => 'expense', 'name' => 'Salaires & Primes'],
    ['type' => 'expense', 'name' => 'Péages & Taxes'],
    ['type' => 'expense', 'name' => 'Assurance & Contrôle technique'],
];

echo "=== Lot 7 - Mise en place Finances (liaison automatique carburant / maintenance) ===\n";
echo $dryRun ? "Mode --dry-run : aucune écriture.\n\n" : "\n";

if (!$dryRun) {
    Database::execute(
        "INSERT IGNORE INTO payment_methods (code, name) VALUES ('cash', 'Espèces'), ('other', 'Autre')"
    );
    echo "[OK] Moyens de paiement « cash » / « other » présents.\n";
}

$companies = Database::select(
    'SELECT id, name, timezone, currency, locale, status FROM companies WHERE deleted_at IS NULL ORDER BY id ASC'
);

$totalFuel = 0;
$totalMaintenance = 0;
$totalSkipped = 0;

foreach ($companies as $company) {
    $companyId = (int) $company['id'];
    $tenant = new Tenant(
        $companyId,
        (string) $company['name'],
        (string) ($company['timezone'] ?? 'UTC'),
        (string) ($company['currency'] ?? 'DZD'),
        (string) ($company['locale'] ?? 'fr'),
        (string) ($company['status'] ?? 'active')
    );

    try {
        if (!$dryRun) {
            foreach ($defaultCategories as $cat) {
                Database::execute(
                    'INSERT IGNORE INTO transaction_categories (company_id, name, type, is_system) VALUES (?, ?, ?, 1)',
                    [$companyId, $cat['name'], $cat['type']]
                );
            }
        }

        $missingCategories = 0;
        foreach ($defaultCategories as $cat) {
            $exists = Database::selectOne(
                'SELECT id FROM transaction_categories WHERE company_id = ? AND deleted_at IS NULL AND type = ? AND name = ? LIMIT 1',
                [$companyId, $cat['type'], $cat['name']]
            );
            if ($exists === null) {
                $missingCategories++;
            }
        }

        $fuelToSync = (int) (Database::selectOne(
            'SELECT COUNT(*) AS n FROM fuel_logs WHERE company_id = ? AND deleted_at IS NULL AND transaction_id IS NULL AND total_amount > 0',
            [$companyId]
        )['n'] ?? 0);
        $maintenanceToSync = (int) (Database::selectOne(
            "SELECT COUNT(*) AS n FROM maintenance_records WHERE company_id = ? AND deleted_at IS NULL AND transaction_id IS NULL AND status = 'done' AND cost > 0",
            [$companyId]
        )['n'] ?? 0);

        if ($dryRun) {
            echo sprintf(
                "- Entreprise #%d (%s) : %d catégorie(s) système manquante(s), %d plein(s) et %d maintenance(s) terminée(s) à rattacher.\n",
                $companyId,
                $company['name'],
                $missingCategories,
                $fuelToSync,
                $maintenanceToSync
            );
            continue;
        }

        $actor = Database::selectOne(
            "SELECT id FROM users WHERE company_id = ? AND deleted_at IS NULL AND status = 'active' ORDER BY id ASC LIMIT 1",
            [$companyId]
        );
        if ($actor === null) {
            echo sprintf(
                "- Entreprise #%d (%s) : aucun utilisateur actif — rattachement différé (%d plein(s), %d maintenance(s) en attente).\n",
                $companyId,
                $company['name'],
                $fuelToSync,
                $maintenanceToSync
            );
            $totalSkipped += $fuelToSync + $maintenanceToSync;
            continue;
        }

        $result = (new FinanceSyncService($tenant))->backfill((int) $actor['id']);
        $totalFuel += $result['fuel'];
        $totalMaintenance += $result['maintenance'];

        echo sprintf(
            "- Entreprise #%d (%s) : catégories complétées, %d plein(s) et %d maintenance(s) rattachés (auteur #%d).\n",
            $companyId,
            $company['name'],
            $result['fuel'],
            $result['maintenance'],
            (int) $actor['id']
        );
    } catch (Throwable $e) {
        echo sprintf("- Entreprise #%d (%s) : [ATTENTION] %s\n", $companyId, $company['name'], $e->getMessage());
    }
}

echo "\n";
if ($dryRun) {
    echo "Dry-run terminé : relancez sans --dry-run pour appliquer.\n";
} else {
    echo sprintf(
        "Mise en place terminée : %d plein(s) et %d maintenance(s) rattachés, %d en attente (sans utilisateur actif).\n",
        $totalFuel,
        $totalMaintenance,
        $totalSkipped
    );
    echo "La liaison automatique est active pour les nouvelles écritures (FuelLogRepository / MaintenanceRepository).\n";
}
