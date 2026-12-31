<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Suite de tests automatisés pour le Lot 3 :
 * Cycle complet d'onboarding (Inscription -> Blocage pending -> Activation Super Admin + Souscription + Catégories financières -> Connexion autorisée).
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot3_onboarding.php
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Session;
use App\Controllers\AdminController;
use App\Controllers\AuthController;

echo "=== Démarrage des tests du Lot 3 (Onboarding & Activation) ===\n\n";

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
    $uniq = (string) random_int(10000, 99999);
    $testRc    = 'RC-LOT3-' . $uniq;
    $testEmail = 'admin.lot3_' . $uniq . '@test-transport.dz';
    $testPass  = bin2hex(random_bytes(20));
    $compEmail = 'contact.lot3_' . $uniq . '@test-transport.dz';
    $compName  = 'Test Transport Lot3 ' . $uniq;

    echo "[1/4] Test de l'inscription publique (/inscription)...\n";

    $registerReq = new Request('POST', '/inscription', [], [
        'company_name'     => $compName,
        'registration_no'  => $testRc,
        'company_email'    => $compEmail,
        'phone'            => '0550123456',
        'city'             => 'Constantine',
        'first_name'       => 'Amine',
        'last_name'        => 'Constantinois',
        'email'            => $testEmail,
        'password'         => $testPass,
        'password_confirm' => $testPass,
    ]);

    $authController = new AuthController();
    $res = $authController->register($registerReq);

    assertTest($res->status() === 302, "L'inscription redirige vers /login (Code HTTP 302)");

    $company = Database::selectOne("SELECT id, status FROM companies WHERE registration_no = ?", [$testRc]);
    assertTest($company !== null, "L'entreprise a bien été créée dans la table companies");
    assertTest(($company['status'] ?? '') === 'pending', "L'entreprise est en statut 'pending'");

    $companyId = (int) $company['id'];

    $user = Database::selectOne("SELECT id, company_id, status FROM users WHERE email = ?", [$testEmail]);
    assertTest($user !== null, "L'utilisateur administrateur a bien été créé dans la table users");
    assertTest(($user['status'] ?? '') === 'pending', "L'utilisateur est en statut 'pending'");
    assertTest((int) $user['company_id'] === $companyId, "L'utilisateur est correctement rattaché à company_id = {$companyId}");

    $userRole = Database::selectOne("SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?", [$user['id']]);
    assertTest(($userRole['code'] ?? '') === 'company_admin', "Le rôle 'company_admin' a bien été attribué dans user_roles");

    echo "\n[2/4] Test du blocage de connexion avant activation...\n";

    $loginAttempt = Auth::attempt($testEmail, $testPass);
    assertTest($loginAttempt['success'] === false, "La tentative de connexion est REFUSÉE tant que le compte/entreprise est pending");
    assertTest(($loginAttempt['error'] ?? '') === 'Identifiants incorrects.', "Le message ne révèle pas le statut du compte");

    echo "\n[3/4] Validation et activation par le Super Administrateur...\n";

    $superAdmin = Database::selectOne("SELECT id FROM users WHERE user_type = 'platform' AND deleted_at IS NULL LIMIT 1");
    if ($superAdmin === null) {
        throw new RuntimeException("Aucun super admin trouvé. Exécutez seed_super_admin.php d'abord.");
    }
    Session::set('credential_stamp', hash('sha256', Database::selectOne('SELECT password_hash FROM users WHERE id = ?', [(int) $superAdmin['id']])['password_hash']));
    Session::set('user_id', (int) $superAdmin['id']);
    Auth::boot();

    $activateReq = new Request('POST', '/admin/companies/activate', [], [
        'target_company_id' => $companyId,
        'plan_code'         => 'pro',
    ]);

    $adminController = new AdminController();
    $actRes = $adminController->activateCompany($activateReq);

    assertTest($actRes->status() === 302, "L'activation redirige vers /admin/dashboard (Code HTTP 302)");

    $companyAfter = Database::selectOne("SELECT status, activated_at FROM companies WHERE id = ?", [$companyId]);
    assertTest(($companyAfter['status'] ?? '') === 'active', "Le statut de l'entreprise est passé à 'active'");
    assertTest(!empty($companyAfter['activated_at']), "Le champ activated_at a été horodaté");

    $userAfter = Database::selectOne("SELECT status FROM users WHERE id = ?", [$user['id']]);
    assertTest(($userAfter['status'] ?? '') === 'active', "Le statut de l'administrateur de l'entreprise est passé à 'active'");

    $sub = Database::selectOne("SELECT s.*, p.code AS plan_code FROM subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.company_id = ?", [$companyId]);
    assertTest($sub !== null, "Un abonnement a bien été créé dans la table subscriptions");
    assertTest(($sub['status'] ?? '') === 'active', "L'abonnement est actif");
    assertTest(($sub['plan_code'] ?? '') === 'pro', "La formule attribuée est bien 'pro'");

    $auditLog = Database::selectOne("SELECT * FROM audit_logs WHERE action = 'company.activated' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$companyId]);
    assertTest($auditLog !== null, "L'action 'company.activated' a bien été tracée dans audit_logs");

    echo "\n[4/4] Vérification des catégories financières automatiques...\n";

    $categories = Database::select(
        "SELECT name, type, is_system FROM transaction_categories WHERE company_id = ? ORDER BY type, name",
        [$companyId]
    );

    assertTest(count($categories) === 8, "8 catégories financières système ont été insérées (3 recettes, 5 dépenses)");

    $expectedIncomes = ['Autres recettes', 'Billetterie', 'Location / Affrètement'];
    $expectedExpenses = [
        'Assurance & Contrôle technique',
        'Carburant',
        'Entretien & Réparations',
        'Péages & Taxes',
        'Salaires & Primes',
    ];

    $actualIncomes = [];
    $actualExpenses = [];
    $allSystem = true;

    foreach ($categories as $cat) {
        if ((int) $cat['is_system'] !== 1) {
            $allSystem = false;
        }
        if ($cat['type'] === 'income') {
            $actualIncomes[] = $cat['name'];
        } elseif ($cat['type'] === 'expense') {
            $actualExpenses[] = $cat['name'];
        }
    }

    sort($actualIncomes);
    sort($actualExpenses);

    assertTest($allSystem, "Toutes les catégories financières insérées portent is_system = 1");
    assertTest($actualIncomes === $expectedIncomes, "Les catégories de recettes correspondent exactement");
    assertTest($actualExpenses === $expectedExpenses, "Les catégories de dépenses correspondent exactement");

    Auth::logout();
    // Use only this test's newly created account, never a deployed account.
    $failure = ['success' => false, 'error' => 'Identifiants incorrects.'];
    for ($i = 0; $i < 5; ++$i) {
        assertTest(Auth::attempt($testEmail, 'wrong') === $failure, 'Échec non révélateur');
    }
    assertTest(Auth::attempt($testEmail, $testPass) === $failure, 'Compte bloqué même avec le bon mot de passe');
    assertTest(Auth::attempt($uniq . '@unknown.invalid', $testPass) === $failure, 'Réponse identique pour un compte inconnu');
    $lock = Database::selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), locked_until) AS remaining FROM users WHERE id = ?', [$user['id']]);
    assertTest((int)$lock['remaining'] > 840 && (int)$lock['remaining'] <= 900, 'Verrou de 15 minutes enregistré');
    Database::execute('UPDATE users SET locked_until = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = ?', [$user['id']]);
    $loginSuccess = Auth::attempt($testEmail, $testPass);
    assertTest($loginSuccess['success'] === true, "La connexion de l'entreprise activée est maintenant 100% SUCCÈS !");

} catch (Throwable $e) {
    echo "ERREUR INATTENDUE : " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $testsFailed++;
}

echo "\n=======================================================\n";
echo "Résultat du Lot 3 : {$testsPassed} test(s) réussi(s), {$testsFailed} test(s) échoué(s).\n";
if ($testsFailed === 0) {
    echo ">> Le Lot 3 (Onboarding, Activation, Catégories financières) est 100% VALIDÉ !\n";
} else {
    echo ">> ATTENTION : Des tests ont échoué.\n";
    exit(1);
}
