<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Compatibilité de l'ancienne page « Comptes chauffeurs » (/chauffeurs/comptes).
 *
 * Depuis le module unifié « Utilisateurs & Comptes », cette URL redirige (302) vers
 * /utilisateurs?role=driver, toujours réservée à l'administrateur d'entreprise
 * (403 sinon, 302 /login si non connecté). La couverture fonctionnelle complète
 * (création, liaisons, reset, désactivation, isolation…) est dans
 * database/test_admin_users.php.
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_admin_driver_accounts.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Core\Tenant;

echo "=== Tests de compatibilité /chauffeurs/comptes (redirection vers /utilisateurs?role=driver) ===\n\n";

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

function makeCompany(string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Compat Comptes {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-COMPAT-{$uniq}", "compat_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    $p = Database::selectOne("SELECT id FROM plans WHERE code = 'pro'");
    if ($p === null) {
        throw new RuntimeException('Formule « pro » introuvable (exécutez seed_plans.sql).');
    }
    Database::execute("INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at) VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)", [$id, (int) $p['id']]);
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

function makeUser(int $companyId, int $roleId, string $email): int
{
    $id = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (?, 'company', ?, ?, 'Test', 'Compat', 'active')",
        [$companyId, $email, password_hash('MotDePasse1234!', PASSWORD_DEFAULT)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$id, $roleId]);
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
 * @return array{status: int|null, error: string|null, message: string, headers: array<string, string|null>}
 */
function send(Router $router, string $path): array
{
    Session::consumeFlash();
    try {
        $response = $router->dispatch(new Request('GET', $path, [], []));
        return ['status' => $response->status(), 'error' => null, 'message' => '', 'headers' => ['Location' => $response->getHeader('Location')]];
    } catch (Throwable $e) {
        return ['status' => null, 'error' => (new ReflectionClass($e))->getShortName(), 'message' => $e->getMessage(), 'headers' => []];
    }
}

function d(array $r): string
{
    return $r['error'] !== null ? "{$r['error']}: {$r['message']}" : 'HTTP ' . $r['status'];
}

try {
    $router = new Router();
    (require dirname(__DIR__) . '/app/Routes/web.php')($router);

    $tA = makeCompany('A');
    $roleId = static function (string $code): int {
        $r = Database::selectOne("SELECT id FROM roles WHERE code = ? AND scope = 'company'", [$code]);
        if ($r === null) {
            throw new RuntimeException("Rôle « {$code} » introuvable (exécutez seed_reference.sql).");
        }
        return (int) $r['id'];
    };

    $uniq = (string) random_int(100000, 999999);
    $adminA = makeUser($tA->id(), $roleId('company_admin'), "compat_admin_{$uniq}@test-transport.dz");
    $driverA = makeUser($tA->id(), $roleId('driver'), "compat_driver_{$uniq}@test-transport.dz");

    loginAs(null);
    $r = send($router, '/chauffeurs/comptes');
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/login', "Non connecté : redirige vers /login", d($r));

    loginAs($adminA);
    $r = send($router, '/chauffeurs/comptes');
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/utilisateurs?role=driver', "Admin entreprise : redirige vers la console unifiée (chauffeurs)", d($r));

    loginAs($driverA);
    $r = send($router, '/chauffeurs/comptes');
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : accès refusé (403), pas de redirection", d($r));

    echo "\n=== Bilan : {$testsPassed} réussis, {$testsFailed} échoué(s) ===\n";
    if ($testsFailed === 0) {
        echo "Compatibilité /chauffeurs/comptes : 100% VALIDÉ (voir test_admin_users.php pour la couverture complète)\n";
    }
    exit($testsFailed > 0 ? 1 : 0);
} catch (Throwable $e) {
    echo "\n[ERREUR FATALE] " . (new ReflectionClass($e))->getShortName() . " : {$e->getMessage()}\n";
    exit(2);
}
