<?php

declare(strict_types=1);

// CLI only. Supply the password via a one-shot environment variable, never argv.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Validator;

$email = strtolower(trim($argv[1] ?? 'superadmin@transport-saas.dz'));
$password = getenv('SEED_ADMIN_PASSWORD');
$firstName = 'Super';
$lastName = 'Admin';
if ($argc > 2 || Validator::make(compact('email', 'password'), ['email' => 'required|email', 'password' => 'required|password'])->fails()) {
    fwrite(STDERR, "Usage : fournir SEED_ADMIN_PASSWORD et exécuter seed_super_admin.php [email].\n");
    exit(1);
}

echo "=== Création / Mise à jour du Super Administrateur ===\n";
echo "Email : {$email}\n";

$role = Database::selectOne("SELECT id, scope FROM roles WHERE code = 'super_admin'");
if ($role === null) {
    fwrite(STDERR, "Erreur : Le rôle 'super_admin' est introuvable. Exécutez d'abord database/seed_reference.sql.\n");
    exit(1);
}
$roleId = (int) $role['id'];

Database::transaction(static function () use ($email, $password, $firstName, $lastName, $roleId): void {
    $existing = Database::selectOne("SELECT id, user_type FROM users WHERE email = ? FOR UPDATE", [$email]);
    $hash = password_hash($password, PASSWORD_DEFAULT);

    if ($existing !== null) {
        if ($existing['user_type'] !== 'platform') {
            throw new RuntimeException('Cet email appartient à une entreprise.');
        }
        $userId = (int) $existing['id'];
        Database::execute(
            "UPDATE users SET password_hash = ?, first_name = ?, last_name = ?, status = 'active', failed_logins = 0, locked_until = NULL, user_type = 'platform', company_id = NULL, deleted_at = NULL WHERE id = ?",
            [$hash, $firstName, $lastName, $userId]
        );
        echo "Utilisateur existant mis à jour (ID : {$userId}).\n";
    } else {
        $userId = Database::insert(
            "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (NULL, 'platform', ?, ?, ?, ?, 'active')",
            [$email, $hash, $firstName, $lastName]
        );
        echo "Nouvel utilisateur créé (ID : {$userId}).\n";
    }

    // Assigner le rôle super_admin
    Database::execute(
        "INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'platform') ON DUPLICATE KEY UPDATE role_id = VALUES(role_id)",
        [$userId, $roleId]
    );

    echo "Rôle 'super_admin' assigné avec succès.\n";
});

echo "Opération terminée avec succès.\n";
