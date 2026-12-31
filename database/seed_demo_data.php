<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Script CLI de génération des données de démonstration multi-entreprises (Lot 2B).
 *
 * Crée deux entreprises distinctes pour tester l'isolation stricte des données :
 * 1. "Trans-Sétif Express" (ID 1)
 *    - Admin : admin@trans-setif.dz
 *    - Bus : 19-123-00 (Mercedes Travego), 19-456-00 (Isuzu Turquoise)
 *    - Arrêts : Gare Routière Sétif, Station Ain Oulmene
 *
 * 2. "Alger Trans Lignes" (ID 2)
 *    - Admin : admin@alger-trans.dz
 *    - Bus : 16-789-00 (MAN Lion's Coach)
 *    - Arrêts : Gare Routière Caroubier, Station Bab Ezzouar
 *
 * Usage :
 *   php database/seed_demo_data.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Validator;

$setif = getenv('DEMO_SETIF_PASSWORD');
$alger = getenv('DEMO_ALGER_PASSWORD');
if ($setif === $alger || Validator::make(compact('setif', 'alger'), ['setif' => 'required|password', 'alger' => 'required|password'])->fails()) {
    fwrite(STDERR, "Deux mots de passe distincts sont requis : DEMO_SETIF_PASSWORD et DEMO_ALGER_PASSWORD.\n");
    exit(1);
}

echo "=== Injection des données de démonstration multi-entreprises ===\n";

Database::transaction(static function () use ($setif, $alger): void {
    // 1. Rôles indispensables
    $adminRole = Database::selectOne("SELECT id FROM roles WHERE code = 'company_admin' AND scope = 'company'");
    if ($adminRole === null) {
        fwrite(STDERR, "Erreur : Le rôle 'company_admin' est introuvable. Exécutez seed_reference.sql d'abord.\n");
        exit(1);
    }
    $companyRoleId = (int) $adminRole['id'];

    // Plan actif
    $plan = Database::selectOne("SELECT id FROM plans WHERE code = 'pro' LIMIT 1")
        ?? Database::selectOne("SELECT id FROM plans LIMIT 1");
    $planId = $plan !== null ? (int) $plan['id'] : 1;

    // 2. Entreprise 1 : Trans-Sétif Express
    $c1 = Database::selectOne("SELECT id FROM companies WHERE registration_no = '00190001'");
    if ($c1 === null) {
        $c1Id = Database::insert(
            "INSERT INTO companies (name, legal_name, registration_no, tax_id, email, phone, city, country, timezone, currency, locale, status, activated_at)
             VALUES ('Trans-Sétif Express', 'SARL Trans-Sétif Express', '00190001', 'NIF-19-001', 'contact@trans-setif.dz', '036123456', 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active', CURRENT_TIMESTAMP)"
        );
    } else {
        $c1Id = (int) $c1['id'];
    }

    // Souscription Entreprise 1
    Database::execute(
        "INSERT IGNORE INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at) VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)",
        [$c1Id, $planId]
    );

    // Utilisateur Admin 1
    $u1Email = 'admin@trans-setif.dz';
    $u1Hash  = password_hash($setif, PASSWORD_DEFAULT);
    $u1 = Database::selectOne("SELECT id FROM users WHERE email = ?", [$u1Email]);
    if ($u1 === null) {
        $u1Id = Database::insert(
            "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status)
             VALUES (?, 'company', ?, ?, 'Karim', 'Sétifi', 'active')",
            [$c1Id, $u1Email, $u1Hash]
        );
    } else {
        $u1Id = (int) $u1['id'];
        Database::execute("UPDATE users SET password_hash = ?, status = 'active', company_id = ? WHERE id = ?", [$u1Hash, $c1Id, $u1Id]);
    }
    Database::execute(
        "INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company') ON DUPLICATE KEY UPDATE role_id = VALUES(role_id)",
        [$u1Id, $companyRoleId]
    );

    // Flotte Entreprise 1
    Database::execute(
        "INSERT IGNORE INTO buses (company_id, plate_number, fleet_number, brand, model, manufacture_year, seats, fuel_type, mileage_km, status)
         VALUES (?, '19-123-00', 'BUS-01', 'Mercedes-Benz', 'Travego', 2021, 51, 'diesel', 45000, 'active'),
                (?, '19-456-00', 'BUS-02', 'Isuzu', 'Turquoise', 2022, 33, 'diesel', 28000, 'active')",
        [$c1Id, $c1Id]
    );

    // Arrêts Entreprise 1
    Database::execute(
        "INSERT IGNORE INTO stops (company_id, name, city, address, latitude, longitude)
         VALUES (?, 'Gare Routière Sétif', 'Sétif', 'Avenue du 8 Mai 1945', 36.191113, 5.413728),
                (?, 'Station Ain Oulmene', 'Ain Oulmene', 'Centre Ville', 35.912300, 5.298100)",
        [$c1Id, $c1Id]
    );

    // 3. Entreprise 2 : Alger Trans Lignes
    $c2 = Database::selectOne("SELECT id FROM companies WHERE registration_no = '00160002'");
    if ($c2 === null) {
        $c2Id = Database::insert(
            "INSERT INTO companies (name, legal_name, registration_no, tax_id, email, phone, city, country, timezone, currency, locale, status, activated_at)
             VALUES ('Alger Trans Lignes', 'EURL Alger Trans Lignes', '00160002', 'NIF-16-002', 'contact@alger-trans.dz', '021789012', 'Alger', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active', CURRENT_TIMESTAMP)"
        );
    } else {
        $c2Id = (int) $c2['id'];
    }

    Database::execute(
        "INSERT IGNORE INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at) VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)",
        [$c2Id, $planId]
    );

    // Utilisateur Admin 2
    $u2Email = 'admin@alger-trans.dz';
    $u2Hash  = password_hash($alger, PASSWORD_DEFAULT);
    $u2 = Database::selectOne("SELECT id FROM users WHERE email = ?", [$u2Email]);
    if ($u2 === null) {
        $u2Id = Database::insert(
            "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status)
             VALUES (?, 'company', ?, ?, 'Mourad', 'Algérois', 'active')",
            [$c2Id, $u2Email, $u2Hash]
        );
    } else {
        $u2Id = (int) $u2['id'];
        Database::execute("UPDATE users SET password_hash = ?, status = 'active', company_id = ? WHERE id = ?", [$u2Hash, $c2Id, $u2Id]);
    }
    Database::execute(
        "INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company') ON DUPLICATE KEY UPDATE role_id = VALUES(role_id)",
        [$u2Id, $companyRoleId]
    );

    // Flotte Entreprise 2
    Database::execute(
        "INSERT IGNORE INTO buses (company_id, plate_number, fleet_number, brand, model, manufacture_year, seats, fuel_type, mileage_km, status)
         VALUES (?, '16-789-00', 'ALGER-01', 'MAN', 'Lion\'s Coach', 2023, 49, 'diesel', 15000, 'active')",
        [$c2Id]
    );

    // Arrêts Entreprise 2
    Database::execute(
        "INSERT IGNORE INTO stops (company_id, name, city, address, latitude, longitude)
         VALUES (?, 'Gare Routière Caroubier', 'Alger', 'Hussein Dey', 36.745600, 3.102300),
                (?, 'Station Bab Ezzouar', 'Bab Ezzouar', 'Près de l\'USTHB', 36.712100, 3.181200)",
        [$c2Id, $c2Id]
    );

    echo "Entreprise 1 créée : Trans-Sétif Express (ID: {$c1Id}) -> Admin: {$u1Email}\n";
    echo "Entreprise 2 créée : Alger Trans Lignes (ID: {$c2Id}) -> Admin: {$u2Email}\n";
});

echo "Données de démo injectées avec succès !\n";
