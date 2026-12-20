<?php

declare(strict_types=1);

/**
 * Tests « Comptes chauffeurs » (/chauffeurs/comptes, administrateurs d'entreprise uniquement) :
 * création de compte (compte + rôle driver + rattachement en une transaction), validations
 * (email/confirmation/longueur), réinitialisation du mot de passe, désactivation/réactivation,
 * connexions réelles vérifiées via Auth::attempt, refus 403 (chauffeur, lecture seule,
 * comptable) et 404 multi-entreprise, protection CSRF, journal d'audit.
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_admin_driver_accounts.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Core\Tenant;
use App\Repositories\DriverRepository;

echo "=== Tests Comptes chauffeurs (admin d'entreprise, /chauffeurs/comptes) ===\n\n";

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
    assertTest($found, $description, 'messages : ' . (json_encode($messages, JSON_UNESCAPED_UNICODE) ?: implode(' | ', $messages)));
}

function makeCompany(string $label): Tenant
{
    $uniq = (string) random_int(100000, 999999);
    $name = "Test Comptes Chauffeurs {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-CPTCH-{$uniq}", "cptch_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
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
        [$companyId, "cptch_{$label}_{$uniq}@test-transport.dz", password_hash('MotDePasse1234!', PASSWORD_DEFAULT), ucfirst($label)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$uid, $roleId]);
    return $uid;
}

function makeRole(string $label, array $permissions): int
{
    $code = 'cptch_' . $label . '_' . random_int(100000, 999999);
    $id   = Database::insert("INSERT INTO roles (code, name, scope) VALUES (?, ?, 'company')", [$code, 'Test Comptes ' . $label]);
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
        $headers  = ['Location' => $response->getHeader('Location')];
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

function addDriver(Tenant $t, string $last, string $first, string $license): int
{
    return (new DriverRepository($t))->insert([
        'first_name' => $first, 'last_name' => $last, 'license_number' => $license,
        'license_expires_on' => '2040-01-01', 'status' => 'active', 'phone' => '0550000000',
    ]);
}

try {
    $router = new Router();
    (require dirname(__DIR__) . '/app/Routes/web.php')($router);

    $tA = makeCompany('A');
    $tB = makeCompany('B');

    $roleRow = static function (string $code): int {
        $r = Database::selectOne("SELECT id FROM roles WHERE code = ? AND scope = 'company'", [$code]);
        if ($r === null) {
            throw new RuntimeException("Rôle « {$code} » introuvable (exécutez seed_reference.sql).");
        }
        return (int) $r['id'];
    };

    $adminA  = makeUser($tA->id(), $roleRow('company_admin'), 'admin');
    $comptaA = makeUser($tA->id(), $roleRow('accountant'), 'compta');
    $viewerA = makeUser($tA->id(), makeRole('viewer', ['finances.view']), 'viewer');
    $adminB  = makeUser($tB->id(), $roleRow('company_admin'), 'adminb');

    $d1 = addDriver($tA, 'Haddad', 'Karim', 'CPTCH-D1');
    $d2 = addDriver($tA, 'Mansouri', 'Sara', 'CPTCH-D2');
    $d3 = addDriver($tA, 'Cherif', 'Yacine', 'CPTCH-D3');
    $dB = addDriver($tB, 'Bensaid', 'Omar', 'CPTCH-DB');

    // Compte préexistant (créé « à la main », comme avant cette page) sur d3 :
    // sert à l'utilisateur chauffeur des tests de permission.
    $driverRole = $roleRow('driver');
    $d3User = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status)
         VALUES (?, 'company', 'd3@exemple.dz', ?, 'Yacine', 'Cherif', 'active')",
        [$tA->id(), password_hash('MotDePasse1234!', PASSWORD_DEFAULT)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$d3User, $driverRole]);
    Database::execute('UPDATE drivers SET user_id = ? WHERE id = ?', [$d3User, $d3]);

    $pw = 'MotDePasse1234!';

    // ------------------------------------------------------------- [1] Page et états initiaux
    echo "\n[1/8] Page des comptes et états initiaux...\n";

    loginAs(null);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/login', "Non connecté : redirige vers /login", d($r));

    loginAs($adminA);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['status'] === 200, "Admin entreprise : page accessible", d($r));
    assertHtml($r, 'Haddad', "La liste contient le chauffeur d1");
    assertHtml($r, 'Sans compte', "d1/d2 sans compte : badge « Sans compte »");
    assertHtml($r, 'Compte actif', "d3 avec compte préexistant : badge « Compte actif »");
    assertHtml($r, 'd3@exemple.dz', "L'email du compte préexistant est affiché");

    $r = send($router, 'GET', '/chauffeurs');
    assertHtml($r, 'href="/chauffeurs/comptes"', "Liste chauffeurs : lien direct vers les comptes (admin)");
    $r = send($router, 'GET', '/dashboard');
    assertHtml($r, 'href="/chauffeurs/comptes"', "Tableau de bord : lien Comptes chauffeurs (admin)");

    // ------------------------------------------------------------- [2] Création de compte
    echo "\n[2/8] Création d'un compte chauffeur (transaction unique)...\n";

    loginAs($adminA);
    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d1, 'email' => 'Karim.Haddad@Exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/chauffeurs/comptes', "Création : redirection vers la page des comptes", d($r));

    $d1Row  = row('drivers', $d1);
    $u1     = (int) ($d1Row['user_id'] ?? 0);
    $user1  = $u1 > 0 ? row('users', $u1) : [];
    assertTest($u1 > 0, "Création : la fiche chauffeur est rattachée (user_id)");
    assertTest(($user1['email'] ?? null) === 'karim.haddad@exemple.dz' && (int) ($user1['company_id'] ?? 0) === $tA->id() && ($user1['status'] ?? null) === 'active', "Création : compte dans la bonne entreprise, actif, email normalisé");
    $roleOf1 = Database::selectOne("SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? LIMIT 1", [$u1]);
    assertTest(($roleOf1['code'] ?? null) === 'driver', "Création : rôle « driver » attribué");
    assertTest(password_verify($pw, (string) ($user1['password_hash'] ?? '')), "Création : mot de passe haché vérifiable");
    assertTest(audit('driver.account_created', $u1), "Audit driver.account_created enregistré");

    $attempt = Auth::attempt('karim.haddad@exemple.dz', $pw);
    assertTest(($attempt['success'] ?? false) === true, "Création : le chauffeur peut se connecter avec son nouveau compte");
    loginAs($adminA);

    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertHtml($r, 'Compte actif', "Après création : badge « Compte actif »");
    assertHtml($r, 'karim.haddad@exemple.dz', "Après création : email affiché dans la liste");
    assertHtml($r, 'Compte créé', "Après création : dernière action journalisée affichée");

    // ------------------------------------------------------------- [3] Validations
    echo "\n[3/8] Validations (doublons, format, confirmation, longueur)...\n";

    loginAs($adminA);
    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d2, 'email' => 'karim.haddad@exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 422, "Doublon email : refusé (422)", d($r));
    assertHtml($r, 'déjà utilisée', "Doublon email : message clair");

    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d2, 'email' => 'pas-un-email',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 422, "Email invalide : refusé (422)", d($r));
    assertHtml($r, 'adresse email valide', "Email invalide : message de format");

    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d2, 'email' => 'sara.mansouri@exemple.dz',
        'password' => $pw, 'password_confirmation' => 'AutreMotDePasse99!',
    ]);
    assertTest($r['status'] === 422, "Confirmation différente : refusée (422)", d($r));
    assertHtml($r, 'ne correspond pas', "Confirmation différente : message explicite");

    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d2, 'email' => 'sara.mansouri@exemple.dz',
        'password' => 'court', 'password_confirmation' => 'court',
    ]);
    assertTest($r['status'] === 422, "Mot de passe trop court : refusé (422)", d($r));
    assertHtml($r, '12 et 200', "Mot de passe trop court : longueur minimale expliquée");

    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d1, 'email' => 'karim.autre@exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 422, "Chauffeur déjà pourvu (envoi forcé) : refusé (422)", d($r));
    assertHtml($r, 'déjà un compte', "Chauffeur déjà pourvu : message explicite");
    assertTest((row('drivers', $d2)['user_id'] ?? null) === null, "Aucun compte créé pendant les refus de validation");

    // ------------------------------------------------------------- [4] Réinitialisation du mot de passe
    echo "\n[4/8] Réinitialisation du mot de passe...\n";

    loginAs($adminA);
    $r = send($router, 'POST', "/chauffeurs/comptes/{$u1}/mot-de-passe", [
        'password' => 'NouveauMotDePasse99!', 'password_confirmation' => 'NouveauMotDePasse99!',
    ]);
    assertTest($r['status'] === 302, "Reset sans case de confirmation : refusé (redirection)", d($r));
    assertFlash('Cochez la case', "Reset sans case : message explicite");
    assertTest(password_verify($pw, (string) (row('users', $u1)['password_hash'] ?? '')), "Reset sans case : mot de passe inchangé");

    $r = send($router, 'POST', "/chauffeurs/comptes/{$u1}/mot-de-passe", [
        'password' => 'NouveauMotDePasse99!', 'password_confirmation' => 'NouveauMotDePasse99!', 'confirm' => '1',
    ]);
    assertTest($r['status'] === 302, "Reset confirmé : redirection", d($r));
    assertTest(password_verify('NouveauMotDePasse99!', (string) (row('users', $u1)['password_hash'] ?? '')), "Reset confirmé : nouveau hash en base");
    assertTest(audit('driver.password_reset', $u1), "Audit driver.password_reset enregistré");
    $attemptNew = Auth::attempt('karim.haddad@exemple.dz', 'NouveauMotDePasse99!');
    assertTest(($attemptNew['success'] ?? false) === true, "Reset : connexion possible avec le nouveau mot de passe");
    $attemptOld = Auth::attempt('karim.haddad@exemple.dz', $pw);
    assertTest(($attemptOld['success'] ?? false) === false, "Reset : l'ancien mot de passe est refusé");
    loginAs($adminA);

    // ------------------------------------------------------------- [5] Désactivation / réactivation
    echo "\n[5/8] Désactivation et réactivation d'un compte...\n";

    loginAs($adminA);
    $r = send($router, 'POST', "/chauffeurs/comptes/{$u1}/statut", ['status' => 'disabled']);
    assertTest($r['status'] === 302, "Désactivation : redirection", d($r));
    assertTest((row('users', $u1)['status'] ?? null) === 'disabled', "Désactivation : users.status = disabled");
    assertTest(audit('driver.account_toggled', $u1), "Audit driver.account_toggled enregistré");
    $attemptDisabled = Auth::attempt('karim.haddad@exemple.dz', 'NouveauMotDePasse99!');
    assertTest(($attemptDisabled['success'] ?? false) === false, "Désactivation : la connexion est refusée");
    loginAs($adminA);

    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertHtml($r, 'Désactivé', "Désactivation : badge « Désactivé » sur la page");
    $d1After = row('drivers', $d1);
    assertTest(($d1After['deleted_at'] ?? null) === null && (int) ($d1After['user_id'] ?? 0) === $u1, "Désactivation : fiche chauffeur intacte et toujours rattachée");

    $r = send($router, 'POST', "/chauffeurs/comptes/{$u1}/statut", ['status' => 'active']);
    assertTest($r['status'] === 302 && (row('users', $u1)['status'] ?? null) === 'active', "Réactivation : users.status = active");
    $attemptBack = Auth::attempt('karim.haddad@exemple.dz', 'NouveauMotDePasse99!');
    assertTest(($attemptBack['success'] ?? false) === true, "Réactivation : la connexion redevient possible");
    loginAs($adminA);

    $r = send($router, 'POST', "/chauffeurs/comptes/{$u1}/statut", ['status' => 'bogus']);
    assertTest($r['status'] === 302 && (row('users', $u1)['status'] ?? null) === 'active', "Statut invalide : refusé sans effet");

    // ------------------------------------------------------------- [6] Permissions (403 strict)
    echo "\n[6/8] Réservé à l'administrateur d'entreprise (403 sinon)...\n";

    loginAs($d3User);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : page refusée (403)", d($r));
    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d2, 'email' => 'sara.mansouri@exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : création refusée (403)", d($r));
    $r = send($router, 'POST', "/chauffeurs/comptes/{$u1}/statut", ['status' => 'disabled']);
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : désactivation d'un compte refusée (403)", d($r));

    loginAs($viewerA);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule (finances.view) : page refusée (403)", d($r));

    loginAs($comptaA);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['error'] === 'ForbiddenException', "Comptable (non company_admin) : page refusée (403)", d($r));

    $r = send($router, 'GET', '/dashboard');
    assertTest($r['status'] === 200 && !str_contains($r['html'], 'href="/chauffeurs/comptes"'), "Comptable : aucun lien Comptes sur /dashboard", d($r));

    loginAs($adminB);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['status'] === 200, "Admin de B : sa propre page est accessible", d($r));
    assertHtml($r, 'Bensaid', "Admin de B : son chauffeur est listé");
    assertTest(!str_contains($r['html'], 'Haddad'), "Admin de B : aucun chauffeur de A n'est divulgué");

    // ------------------------------------------------------------- [7] Isolation multi-entreprise (404)
    echo "\n[7/8] Isolation entre entreprises (404)...\n";

    loginAs($adminA);
    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $dB, 'email' => 'omar.bensaid@exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['error'] === 'NotFoundException', "Création pour un chauffeur de B : 404", d($r));
    $r = send($router, 'POST', "/chauffeurs/comptes/{$adminB}/mot-de-passe", [
        'password' => 'NouveauMotDePasse99!', 'password_confirmation' => 'NouveauMotDePasse99!', 'confirm' => '1',
    ]);
    assertTest($r['error'] === 'NotFoundException', "Reset d'un compte de B : 404", d($r));
    $r = send($router, 'POST', "/chauffeurs/comptes/{$adminB}/statut", ['status' => 'disabled']);
    assertTest($r['error'] === 'NotFoundException', "Désactivation d'un compte de B : 404", d($r));
    assertTest((row('users', $adminB)['status'] ?? null) === 'active', "Le compte de B est intact");

    loginAs($adminB);
    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $dB, 'email' => 'karim.haddad@exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 422, "Email déjà utilisé dans A (unicité globale) : refusé chez B (422)", d($r));
    assertHtml($r, 'déjà utilisée', "Unicité globale : message explicite");

    // ------------------------------------------------------------- [8] CSRF
    echo "\n[8/8] Protection CSRF...\n";

    loginAs($adminA);
    $r = send($router, 'POST', '/chauffeurs/comptes', [
        'driver_id' => (string) $d2, 'email' => 'sara.mansouri@exemple.dz',
        'password' => $pw, 'password_confirmation' => $pw,
    ], false);
    assertTest($r['error'] === 'HttpException', "POST sans jeton CSRF : refusé", d($r));

    // ------------------------------------------------------------- bilan
    echo "\n=== Bilan : {$testsPassed} réussis, {$testsFailed} échoué(s) ===\n";
    if ($testsFailed === 0) {
        echo "Comptes chauffeurs (admin) : 100% VALIDÉ\n";
    }
    exit($testsFailed > 0 ? 1 : 0);
} catch (Throwable $e) {
    echo "\n[ERREUR FATALE] " . (new ReflectionClass($e))->getShortName() . " : {$e->getMessage()}\n";
    exit(2);
}
