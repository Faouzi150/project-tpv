<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests « Utilisateurs & Comptes » (/utilisateurs, console admin unique réservée à
 * l'administrateur d'entreprise) : liste filtrable (rôle + recherche), création de compte
 * (chauffeur avec/sans liaison à une fiche, comptable, transaction unique), validations
 * (email/confirmation/longueur/rôle), double rattachement interdit, réinitialisation du
 * mot de passe, désactivation/réactivation, auto-désactivation bloquée, connexions réelles
 * vérifiées via Auth::attempt, refus 403 (chauffeur, comptable, responsable parc, lecture
 * seule), isolation multi-entreprise (404), protection CSRF, journal d'audit, raccourcis
 * contextuels (/dashboard, /chauffeurs?role=driver, /finances?role=accountant) et
 * redirection de compatibilité de l'ancienne page /chauffeurs/comptes.
 * Prérequis : seed_reference.sql, seed_plans.sql, seed_super_admin.php.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_admin_users.php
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

echo "=== Tests Utilisateurs & Comptes (admin d'entreprise, /utilisateurs) ===\n\n";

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

function assertHtmlNot(array $r, string $needle, string $description): void
{
    global $htmlReadable;
    if (!$htmlReadable) {
        echo "  [IGNORÉ] {$description} (HTML illisible en CLI)\n";
        return;
    }
    assertTest(!str_contains($r['html'], $needle), $description, "« {$needle} » présent à tort dans la page");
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
    $name = "Test Utilisateurs {$label} {$uniq}";
    $id   = Database::insert(
        'INSERT INTO companies (name, registration_no, email, city, country, timezone, currency, locale, status, activated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$name, "RC-USR-{$uniq}", "usr_{$uniq}@test-transport.dz", 'Sétif', 'DZ', 'Africa/Algiers', 'DZD', 'fr', 'active']
    );
    $p = Database::selectOne("SELECT id FROM plans WHERE code = 'pro'");
    if ($p === null) {
        throw new RuntimeException('Formule « pro » introuvable (exécutez seed_plans.sql).');
    }
    Database::execute("INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at) VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)", [$id, (int) $p['id']]);
    return new Tenant($id, $name, 'Africa/Algiers', 'DZD', 'fr', 'active');
}

/** @return array{id: int, email: string} */
function makeUser(int $companyId, int $roleId, string $label, string $firstName, string $lastName): array
{
    $uniq  = (string) random_int(100000, 999999);
    $email = "usr_{$label}_{$uniq}@test-transport.dz";
    $id    = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status) VALUES (?, 'company', ?, ?, ?, ?, 'active')",
        [$companyId, $email, password_hash('MotDePasse1234!', PASSWORD_DEFAULT), $firstName, $lastName]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$id, $roleId]);
    return ['id' => $id, 'email' => $email];
}

function makeRole(string $label, array $permissions): int
{
    $code = 'usr_' . $label . '_' . random_int(100000, 999999);
    $id   = Database::insert("INSERT INTO roles (code, name, scope) VALUES (?, ?, 'company')", [$code, 'Test Utilisateurs ' . $label]);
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
        Session::set('credential_stamp', hash('sha256', Database::selectOne('SELECT password_hash FROM users WHERE id = ?', [$userId])['password_hash']));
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

function userByEmail(string $email): array
{
    return Database::selectOne('SELECT * FROM users WHERE email = ?', [$email]) ?? [];
}

function roleCodeOf(int $userId): string
{
    $r = Database::selectOne("SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? LIMIT 1", [$userId]);
    return (string) ($r['code'] ?? '');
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

    $admin = makeUser($tA->id(), $roleRow('company_admin'), 'admin', 'Admin', 'Administrateur');
    $compta = makeUser($tA->id(), $roleRow('accountant'), 'compta', 'Compta', 'Comptable');
    $fleet = makeUser($tA->id(), $roleRow('fleet_manager'), 'fleet', 'Fleet', 'Gestionnaire');
    $viewerRoleId = makeRole('viewer', ['finances.view']);   // rôle sur mesure (hors liste métier seedée)
    $viewer = makeUser($tA->id(), $viewerRoleId, 'viewer', 'Viewer', 'Observateur');
    $adminB = makeUser($tB->id(), $roleRow('company_admin'), 'adminb', 'AdminB', 'AdministrateurB');

    $d1 = addDriver($tA, 'Haddad', 'Karim', 'USR-D1');
    $d2 = addDriver($tA, 'Mansouri', 'Sara', 'USR-D2');
    $d3 = addDriver($tA, 'Cherif', 'Yacine', 'USR-D3');
    $dB = addDriver($tB, 'Bensaid', 'Omar', 'USR-DB');

    // Emails uniques par exécution : l'unicité de l'email est globale (suppressions incluses),
    // un email fixe entrerait en collision avec les exécutions précédentes des tests.
    $sfx            = (string) random_int(100000, 999999);
    $emailD3        = "usr.d3.{$sfx}@exemple.dz";
    $emailKarim     = "karim.haddad.{$sfx}@exemple.dz";
    $emailSara      = "sara.mansouri.{$sfx}@exemple.dz";
    $emailNadia     = "nadia.compta.{$sfx}@exemple.dz";
    $emailValid     = "validation.{$sfx}@exemple.dz";
    $emailAdminRole = "test-admin-role.{$sfx}@exemple.dz";
    $emailBogusRole = "test-bogus-role.{$sfx}@exemple.dz";
    $emailDouble    = "double.lien.{$sfx}@exemple.dz";
    $emailOmar      = "omar.bensaid.{$sfx}@exemple.dz";
    $emailXY        = "x.y.{$sfx}@exemple.dz";
    $emailCsrf      = "csrf.{$sfx}@exemple.dz";

    // Compte chauffeur préexistant (créé « à la main », comme avant cette console) sur d3 :
    // sert à l'utilisateur chauffeur des tests de permission et au badge « Lié ».
    $d3User = Database::insert(
        "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status)
         VALUES (?, 'company', ?, ?, 'Yacine', 'Cherif', 'active')",
        [$tA->id(), $emailD3, password_hash('MotDePasse1234!', PASSWORD_DEFAULT)]
    );
    Database::execute("INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')", [$d3User, $roleRow('driver')]);
    Database::execute('UPDATE drivers SET user_id = ? WHERE id = ?', [$d3User, $d3]);

    $pw = bin2hex(random_bytes(20));

    // ------------------------------------------------------------- [1] Page, filtres, recherche, raccourcis
    echo "\n[1/10] Page /utilisateurs, filtres, recherche et raccourcis...\n";

    loginAs(null);
    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/login', "Non connecté : redirige vers /login", d($r));

    loginAs($admin['id']);
    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['status'] === 200, "Admin entreprise : page accessible", d($r));
    assertHtml($r, $admin['email'], "Liste complète : l'admin lui-même est présent");
    assertHtml($r, '(vous)', "Liste complète : mention « (vous) » sur son propre compte");
    assertHtml($r, $compta['email'], "Liste complète : le comptable préexistant est présent");
    assertHtml($r, $emailD3, "Liste complète : le chauffeur préexistant est présent");
    assertHtml($r, 'Actif', "Badge de statut « Actif »");
    assertHtml($r, 'Lié', "Badge « Lié » pour la fiche chauffeur rattachée (d3)");
    assertHtml($r, 'désactivation impossible', "Son propre compte ne propose pas la désactivation");
    assertHtmlNot($r, '<option value="usr_viewer', "Sélecteur de création : le rôle sur mesure de test n'est pas proposé");

    $r = send($router, 'GET', '/utilisateurs', [], true, ['role' => 'driver']);
    assertHtml($r, $emailD3, "Filtre chauffeurs : le chauffeur est présent");
    assertHtmlNot($r, $compta['email'], "Filtre chauffeurs : le comptable est absent");

    $r = send($router, 'GET', '/utilisateurs', [], true, ['role' => 'accountant']);
    assertHtml($r, $compta['email'], "Filtre comptables : le comptable est présent");
    assertHtmlNot($r, $admin['email'], "Filtre comptables : l'admin est absent");

    $r = send($router, 'GET', '/utilisateurs', [], true, ['role' => 'other']);
    assertHtml($r, $admin['email'], "Filtre « autres » : l'admin est présent");
    assertHtmlNot($r, $compta['email'], "Filtre « autres » : le comptable est absent");
    assertHtmlNot($r, $emailD3, "Filtre « autres » : le chauffeur est absent");

    $r = send($router, 'GET', '/utilisateurs', [], true, ['q' => 'Comptable']);
    assertHtml($r, $compta['email'], "Recherche par nom : le comptable est trouvé");
    assertHtmlNot($r, $admin['email'], "Recherche par nom : les autres utilisateurs sont absents");

    $r = send($router, 'GET', '/dashboard');
    assertHtml($r, 'href="/utilisateurs"', "Tableau de bord : lien Utilisateurs & Comptes (admin)");
    $r = send($router, 'GET', '/chauffeurs');
    assertHtml($r, 'href="/utilisateurs?role=driver"', "Chauffeurs : raccourci vers la console filtrée chauffeurs");
    $r = send($router, 'GET', '/finances');
    assertHtml($r, 'href="/utilisateurs?role=accountant"', "Finances : raccourci vers la console filtrée comptables");
    $r = send($router, 'GET', '/bus');
    assertHtml($r, 'href="/utilisateurs"', "Menu principal : entrée Utilisateurs présente (admin)");

    // ------------------------------------------------------------- [2] Création chauffeur (avec et sans fiche)
    echo "\n[2/10] Création de comptes chauffeurs (liaison fiche, transaction unique)...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'Karim', 'last_name' => 'Haddad', 'email' => 'Karim.Haddad.' . $sfx . '@Exemple.dz',
        'role' => 'driver', 'driver_id' => (string) $d1,
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/utilisateurs?role=driver', "Création chauffeur lié : redirection vers la liste filtrée", d($r));

    $user1 = userByEmail($emailKarim);
    $u1 = (int) ($user1['id'] ?? 0);
    assertTest($u1 > 0 && (int) ($user1['company_id'] ?? 0) === $tA->id() && ($user1['status'] ?? null) === 'active', "Création chauffeur lié : compte de l'entreprise, actif, email normalisé");
    assertTest(roleCodeOf($u1) === 'driver', "Création chauffeur lié : rôle « driver » attribué");
    assertTest((int) (row('drivers', $d1)['user_id'] ?? 0) === $u1, "Création chauffeur lié : drivers.user_id rattaché dans la même transaction");
    assertTest(password_verify($pw, (string) ($user1['password_hash'] ?? '')), "Création chauffeur lié : mot de passe haché vérifiable");
    assertTest(audit('user.account_created', $u1), "Audit user.account_created enregistré");

    $attempt = Auth::attempt($emailKarim, $pw);
    assertTest(($attempt['success'] ?? false) === true, "Création chauffeur lié : connexion possible avec le nouveau compte");
    loginAs($admin['id']);

    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'Sara', 'last_name' => 'Mansouri', 'email' => $emailSara,
        'role' => 'driver', 'driver_id' => '',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 302, "Création chauffeur sans fiche : redirection", d($r));
    $user2 = userByEmail($emailSara);
    $u2 = (int) ($user2['id'] ?? 0);
    assertTest($u2 > 0 && roleCodeOf($u2) === 'driver', "Création chauffeur sans fiche : compte créé avec rôle driver");

    $r = send($router, 'GET', '/utilisateurs', [], true, ['role' => 'driver']);
    assertHtml($r, 'Non lié', "Chauffeur sans fiche : badge « Non lié »");
    assertHtml($r, $emailSara, "Chauffeur sans fiche : email affiché dans la liste filtrée");

    // ------------------------------------------------------------- [3] Création comptable
    echo "\n[3/10] Création d'un compte comptable...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'Nadia', 'last_name' => 'Comptable2', 'email' => $emailNadia,
        'role' => 'accountant', 'driver_id' => (string) $d2,
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/utilisateurs?role=accountant', "Création comptable : redirection vers la liste filtrée comptables", d($r));
    $user3 = userByEmail($emailNadia);
    $u3 = (int) ($user3['id'] ?? 0);
    assertTest($u3 > 0 && roleCodeOf($u3) === 'accountant', "Création comptable : rôle « accountant » attribué");
    assertTest((row('drivers', $d2)['user_id'] ?? null) === null, "Création comptable : la fiche chauffeur transmise n'est PAS rattachée (rôle non chauffeur)");
    $attempt3 = Auth::attempt($emailNadia, $pw);
    assertTest(($attempt3['success'] ?? false) === true, "Création comptable : connexion possible");
    loginAs($admin['id']);

    // ------------------------------------------------------------- [4] Validations
    echo "\n[4/10] Validations (doublon, format, confirmation, longueur, rôle)...\n";

    loginAs($admin['id']);
    $base = [
        'first_name' => 'Test', 'last_name' => 'Validation', 'email' => $emailValid,
        'role' => 'accountant', 'driver_id' => '',
        'password' => $pw, 'password_confirmation' => $pw,
    ];

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'email' => $emailKarim]);
    assertTest($r['status'] === 422, "Doublon email : refusé (422)", d($r));
    assertHtml($r, 'déjà utilisée', "Doublon email : message clair");

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'email' => 'pas-un-email']);
    assertTest($r['status'] === 422, "Email invalide : refusé (422)", d($r));
    assertHtml($r, 'adresse email valide', "Email invalide : message de format");

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'password_confirmation' => 'AutreMotDePasse99!']);
    assertTest($r['status'] === 422, "Confirmation différente : refusée (422)", d($r));
    assertHtml($r, 'ne correspond pas', "Confirmation différente : message explicite");

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'password' => 'court', 'password_confirmation' => 'court']);
    assertTest($r['status'] === 422, "Mot de passe trop court : refusé (422)", d($r));
    assertHtml($r, '15 caractères', "Mot de passe trop court : longueur minimale expliquée");

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'first_name' => '']);
    assertTest($r['status'] === 422, "Prénom manquant : refusé (422)", d($r));
    assertHtml($r, 'obligatoire', "Prénom manquant : message explicite");

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'email' => $emailAdminRole, 'role' => 'company_admin']);
    assertTest($r['status'] === 422 && userByEmail($emailAdminRole) === [], "Rôle company_admin interdit à la création : refusé (422), aucun compte créé", d($r));

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'email' => $emailBogusRole, 'role' => 'bogus']);
    assertTest($r['status'] === 422, "Rôle inexistant : refusé (422)", d($r));

    $customRoleCode = (string) (Database::selectOne('SELECT code FROM roles WHERE id = ?', [$viewerRoleId])['code'] ?? '');
    $r = send($router, 'POST', '/utilisateurs', [...$base, 'email' => "test-custom-role.{$sfx}@exemple.dz", 'role' => $customRoleCode]);
    assertTest($r['status'] === 422, "Rôle sur mesure hors liste métier : refusé (422)", d($r));

    $r = send($router, 'POST', '/utilisateurs', [...$base, 'role' => 'driver', 'driver_id' => 'abc']);
    assertTest($r['status'] === 422, "Fiche chauffeur non entière : refusée (422)", d($r));

    assertTest(userByEmail($emailValid) === [] && (row('drivers', $d2)['user_id'] ?? null) === null, "Aucun compte créé pendant les refus de validation");

    // ------------------------------------------------------------- [5] Double rattachement interdit
    echo "\n[5/10] Double rattachement d'une fiche chauffeur interdit...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'Autre', 'last_name' => 'Chauffeur', 'email' => $emailDouble,
        'role' => 'driver', 'driver_id' => (string) $d1,
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 422, "Fiche déjà rattachée (envoi forcé) : refusée (422)", d($r));
    assertHtml($r, 'déjà rattachée', "Fiche déjà rattachée : message explicite");
    assertTest(userByEmail($emailDouble) === [], "Double rattachement : aucun second compte créé");
    assertTest((int) (row('drivers', $d1)['user_id'] ?? 0) === $u1, "Double rattachement : la fiche reste rattachée au premier compte");

    // ------------------------------------------------------------- [6] Réinitialisation du mot de passe
    echo "\n[6/10] Réinitialisation du mot de passe...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', "/utilisateurs/{$u2}/mot-de-passe", [
        'password' => 'NouveauMotDePasse99!', 'password_confirmation' => 'NouveauMotDePasse99!',
        'list_role' => 'driver', 'list_q' => '',
    ]);
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/utilisateurs?role=driver', "Reset sans case de confirmation : refusé, retour à la liste filtrée", d($r));
    assertFlash('Cochez la case', "Reset sans case : message explicite");
    assertTest(password_verify($pw, (string) (row('users', $u2)['password_hash'] ?? '')), "Reset sans case : mot de passe inchangé");

    $r = send($router, 'POST', "/utilisateurs/{$u2}/mot-de-passe", [
        'password' => 'NouveauMotDePasse99!', 'password_confirmation' => 'NouveauMotDePasse99!', 'confirm' => '1',
        'list_role' => 'driver', 'list_q' => '',
    ]);
    assertTest($r['status'] === 302, "Reset confirmé : redirection", d($r));
    assertTest(password_verify('NouveauMotDePasse99!', (string) (row('users', $u2)['password_hash'] ?? '')), "Reset confirmé : nouveau hash en base");
    assertTest(audit('user.password_reset', $u2), "Audit user.password_reset enregistré");
    $attemptNew = Auth::attempt($emailSara, 'NouveauMotDePasse99!');
    assertTest(($attemptNew['success'] ?? false) === true, "Reset : connexion possible avec le nouveau mot de passe");
    $attemptOld = Auth::attempt($emailSara, $pw);
    assertTest(($attemptOld['success'] ?? false) === false, "Reset : l'ancien mot de passe est refusé");
    loginAs($admin['id']);

    // ------------------------------------------------------------- [7] Désactivation / réactivation / auto-désactivation
    echo "\n[7/10] Désactivation, réactivation et auto-désactivation bloquée...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', "/utilisateurs/{$u1}/statut", ['status' => 'disabled', 'list_role' => 'driver', 'list_q' => '']);
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/utilisateurs?role=driver', "Désactivation : redirection vers la liste filtrée", d($r));
    assertTest((row('users', $u1)['status'] ?? null) === 'disabled', "Désactivation : users.status = disabled");
    assertTest(audit('user.account_toggled', $u1), "Audit user.account_toggled enregistré");
    $attemptDisabled = Auth::attempt($emailKarim, $pw);
    assertTest(($attemptDisabled['success'] ?? false) === false, "Désactivation : la connexion est refusée");
    loginAs($admin['id']);

    $r = send($router, 'GET', '/utilisateurs', [], true, ['role' => 'driver']);
    assertHtml($r, 'Désactivé', "Désactivation : badge « Désactivé » dans la liste");
    $d1After = row('drivers', $d1);
    assertTest(($d1After['deleted_at'] ?? null) === null && (int) ($d1After['user_id'] ?? 0) === $u1, "Désactivation : fiche chauffeur intacte et toujours rattachée");

    $r = send($router, 'POST', "/utilisateurs/{$u1}/statut", ['status' => 'active']);
    assertTest($r['status'] === 302 && (row('users', $u1)['status'] ?? null) === 'active', "Réactivation : users.status = active");
    $attemptBack = Auth::attempt($emailKarim, $pw);
    assertTest(($attemptBack['success'] ?? false) === true, "Réactivation : la connexion redevient possible");
    loginAs($admin['id']);

    $r = send($router, 'POST', "/utilisateurs/{$admin['id']}/statut", ['status' => 'disabled']);
    assertTest($r['status'] === 302, "Auto-désactivation : refusée (redirection)", d($r));
    assertFlash('votre propre compte', "Auto-désactivation : message explicite");
    assertTest((row('users', $admin['id'])['status'] ?? null) === 'active', "Auto-désactivation : le compte administrateur reste actif");

    $r = send($router, 'POST', "/utilisateurs/{$u1}/statut", ['status' => 'bogus']);
    assertTest($r['status'] === 302 && (row('users', $u1)['status'] ?? null) === 'active', "Statut invalide : refusé sans effet");

    // ------------------------------------------------------------- [8] Permissions (403 strict)
    echo "\n[8/10] Réservé à l'administrateur d'entreprise (403 sinon)...\n";

    loginAs($d3User);
    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : page refusée (403)", d($r));
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'X', 'last_name' => 'Y', 'email' => $emailXY, 'role' => 'driver',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : création refusée (403)", d($r));
    $r = send($router, 'POST', "/utilisateurs/{$u1}/statut", ['status' => 'disabled']);
    assertTest($r['error'] === 'ForbiddenException', "Chauffeur : désactivation d'un compte refusée (403)", d($r));

    loginAs($compta['id']);
    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['error'] === 'ForbiddenException', "Comptable (non company_admin) : page refusée (403)", d($r));
    $r = send($router, 'GET', '/dashboard');
    assertHtmlNot($r, 'href="/utilisateurs"', "Comptable : aucun lien Utilisateurs sur /dashboard");
    $r = send($router, 'GET', '/finances');
    assertHtmlNot($r, 'href="/utilisateurs?role=accountant"', "Comptable : aucun raccourci comptables sur /finances");
    assertHtmlNot($r, 'href="/utilisateurs"', "Comptable : aucune entrée Utilisateurs dans le menu principal");

    loginAs($fleet['id']);
    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['error'] === 'ForbiddenException', "Responsable parc (non company_admin) : page refusée (403)", d($r));

    loginAs($viewer['id']);
    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['error'] === 'ForbiddenException', "Lecture seule (finances.view) : page refusée (403)", d($r));

    // ------------------------------------------------------------- [9] Isolation multi-entreprise (404)
    echo "\n[9/10] Isolation entre entreprises (404)...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', "/utilisateurs/{$adminB['id']}/mot-de-passe", [
        'password' => 'NouveauMotDePasse99!', 'password_confirmation' => 'NouveauMotDePasse99!', 'confirm' => '1',
    ]);
    assertTest($r['error'] === 'NotFoundException', "Reset d'un compte de B : 404", d($r));
    $r = send($router, 'POST', "/utilisateurs/{$adminB['id']}/statut", ['status' => 'disabled']);
    assertTest($r['error'] === 'NotFoundException', "Désactivation d'un compte de B : 404", d($r));
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'Omar', 'last_name' => 'Bensaid', 'email' => $emailOmar,
        'role' => 'driver', 'driver_id' => (string) $dB,
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['error'] === 'NotFoundException', "Liaison d'une fiche de B : 404", d($r));
    assertTest((row('users', $adminB['id'])['status'] ?? null) === 'active', "Le compte de B est intact");

    loginAs($adminB['id']);
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'Copie', 'last_name' => 'Email', 'email' => $emailKarim,
        'role' => 'accountant',
        'password' => $pw, 'password_confirmation' => $pw,
    ]);
    assertTest($r['status'] === 422, "Email déjà utilisé dans A (unicité globale) : refusé chez B (422)", d($r));
    assertHtml($r, 'déjà utilisée', "Unicité globale : message explicite");

    $r = send($router, 'GET', '/utilisateurs');
    assertTest($r['status'] === 200, "Admin de B : sa propre console est accessible", d($r));
    assertHtml($r, $adminB['email'], "Admin de B : son propre compte est listé");
    assertHtmlNot($r, $emailKarim, "Admin de B : aucun compte de A n'est divulgué");
    assertHtmlNot($r, $admin['email'], "Admin de B : l'admin de A n'est pas divulgué");

    // ------------------------------------------------------------- [10] CSRF + compatibilité ancienne URL
    echo "\n[10/10] Protection CSRF et redirection de l'ancienne page chauffeurs...\n";

    loginAs($admin['id']);
    $r = send($router, 'POST', '/utilisateurs', [
        'first_name' => 'X', 'last_name' => 'Y', 'email' => $emailCsrf, 'role' => 'driver',
        'password' => $pw, 'password_confirmation' => $pw,
    ], false);
    assertTest($r['error'] === 'HttpException', "POST sans jeton CSRF : refusé", d($r));

    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['status'] === 302 && ($r['headers']['Location'] ?? null) === '/utilisateurs?role=driver', "Ancienne page /chauffeurs/comptes : redirige vers la console filtrée chauffeurs", d($r));

    loginAs($d3User);
    $r = send($router, 'GET', '/chauffeurs/comptes');
    assertTest($r['error'] === 'ForbiddenException', "Ancienne page /chauffeurs/comptes : 403 pour un chauffeur", d($r));

    // ------------------------------------------------------------- bilan
    echo "\n=== Bilan : {$testsPassed} réussis, {$testsFailed} échoué(s) ===\n";
    if ($testsFailed === 0) {
        echo "Utilisateurs & Comptes (admin) : 100% VALIDÉ\n";
    }
    exit($testsFailed > 0 ? 1 : 0);
} catch (Throwable $e) {
    echo "\n[ERREUR FATALE] " . (new ReflectionClass($e))->getShortName() . " : {$e->getMessage()}\n";
    exit(2);
}
