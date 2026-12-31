<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';

/**
 * Tests Lot 8 - vérifications statiques de l'interface (Design SaaS, badges, responsive) :
 * feuille de tokens chargée par le layout, aucun JavaScript ni style inline dans les vues
 * de l'espace entreprise (hors espace plateforme admin/, inchangé), système de badges en
 * place sur les écrans clés, tableaux encapsulés, montants en chiffres tabulaires,
 * inputmode sur les champs numériques/DZD, CSP inchangée (aucun 'unsafe-inline' ajouté).
 * Contrainte : aucun accès base de données — uniquement le système de fichiers.
 *
 * Usage :
 *   /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot8_ui.php
 */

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

function readFileOrFail(string $path): string
{
    if (!is_file($path)) {
        throw new RuntimeException("Fichier introuvable : {$path}");
    }
    return (string) file_get_contents($path);
}

/** @return list<string> chemins des vues (hors espace plateforme admin/, inchangé par le Lot 8) */
function tenantViews(string $base): array
{
    $files = [];
    $it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/app/Views', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $path = str_replace('\\', '/', $file->getPathname());
            if (!str_contains($path, '/Views/admin/')) {
                $files[] = $path;
            }
        }
    }
    sort($files);
    return $files;
}

echo "=== Tests Lot 8 (vérifications statiques UI / CSP / responsive) ===\n";

try {
    $base = dirname(__DIR__);

    // ------------------------------------------------------------- [1] Feuille de tokens
    echo "\n[1/6] Feuille de style centralisée et tokens...\n";

    $cssPath = $base . '/public/assets/css/saas-tokens.css';
    assertTest(is_file($cssPath), "public/assets/css/saas-tokens.css existe");
    $css = readFileOrFail($cssPath);
    foreach (['--surface', '--border', '--text', '--accent', '--success', '--warning', '--danger', '--info'] as $token) {
        assertTest(str_contains($css, $token . ':'), "Token {$token} défini");
    }
    assertTest(str_contains($css, 'font-variant-numeric: tabular-nums'), "Chiffres tabulaires (montants/km/litres/marges)");
    assertTest(str_contains($css, '.table-wrap') && str_contains($css, 'overflow-x: auto'), "Tableaux encapsulés (overflow-x: auto)");
    foreach (['.badge-critical', '.badge-warning', '.badge-info', '.badge-success', '.badge-danger', '.badge-neutral', '.badge-system', '.badge-auto', '.confirm', '.empty'] as $cls) {
        assertTest(str_contains($css, $cls), "Classe {$cls} définie");
    }
    assertTest(str_contains($css, '@media (max-width: 760px)'), "Breakpoint mobile (tiroir + formulaires pleine largeur)");
    assertTest(str_contains($css, '.nav-toggle:checked'), "Tiroir mobile en CSS pur (.nav-toggle:checked)");

    $layout = readFileOrFail($base . '/app/Views/layouts/app.php');
    assertTest(str_contains($layout, '<link rel="stylesheet" href="/assets/css/saas-tokens.css">'), "Le layout charge la feuille de tokens");

    // ------------------------------------------------------------- [2] CSP : zéro inline
    echo "\n[2/6] Compatibilité CSP stricte (zéro JS inline, zéro style inline)...\n";

    $views = tenantViews($base);
    assertTest($views !== [], 'Vues de l\'espace entreprise inventoriées', count($views) . ' fichier(s)');
    $offenders = [];
    foreach ($views as $file) {
        $html = (string) file_get_contents($file);
        $rel  = str_replace($base . '/', '', $file);
        if (stripos($html, '<script') !== false) {
            $offenders[] = "{$rel} (<script)";
        }
        if (preg_match('/<style[\s>]/i', $html) === 1) {
            $offenders[] = "{$rel} (<style>)";
        }
        if (preg_match('/\sstyle\s*=/i', $html) === 1) {
            $offenders[] = "{$rel} (attribut style=)";
        }
        if (preg_match('/\son[a-zA-Z]+\s*=/', $html) === 1) {
            $offenders[] = "{$rel} (gestionnaire inline on*=)";
        }
    }
    assertTest($offenders === [], "Aucun <script>, <style>, style= ni on*= dans les vues entreprise", implode(' ; ', $offenders));

    $security = readFileOrFail($base . '/config/security.php');
    assertTest(str_contains($security, "style-src 'self'") && !str_contains($security, 'unsafe-inline'), "CSP inchangée : aucun 'unsafe-inline' ajouté");

    // ------------------------------------------------------------- [3] Navigation tiroir
    echo "\n[3/6] Navigation repliable mobile (CSS pur, sans JavaScript)...\n";

    $nav = readFileOrFail($base . '/app/Views/partials/fleet_nav.php');
    assertTest(str_contains($nav, 'type="checkbox"') && str_contains($nav, 'id="nav-toggle"'), "Case à cocher du tiroir présente");
    assertTest(str_contains($nav, 'for="nav-toggle"'), "Label bouton du tiroir présent");
    assertTest(str_contains($nav, 'href="/finances"'), "Lien Finances toujours dans la navigation");
    assertTest(str_contains($nav, 'Déconnexion'), "Déconnexion toujours présente");

    // ------------------------------------------------------------- [4] Badges et tableaux encapsulés
    echo "\n[4/6] Badges d'alertes et tableaux encapsulés sur les écrans clés...\n";

    $expect = [
        'app/Views/alerts/index.php'          => ['badge badge-critical', 'badge badge-warning', 'table-wrap'],
        'app/Views/dashboard/index.php'       => ['badge badge-critical', 'href="/finances"'],
        'app/Views/departures/index.php'      => ['badge ', 'table-wrap'],
        'app/Views/maintenances/index.php'    => ['badge ', 'table-wrap', 'class="num"'],
        'app/Views/incidents/index.php'       => ['badge-critical', 'table-wrap'],
        'app/Views/documents/index.php'       => ['badge badge-neutral', 'table-wrap'],
        'app/Views/fuel/index.php'            => ['table-wrap', 'class="num"'],
        'app/Views/finances/dashboard.php'    => ['badge-success', 'table-wrap', 'class="num"'],
        'app/Views/finances/transactions.php' => ['badge-auto', 'badge-success', 'table-wrap', 'class="num"'],
        'app/Views/finances/categories.php'   => ['badge-system', 'table-wrap'],
    ];
    foreach ($expect as $file => $needles) {
        $content = readFileOrFail($base . '/' . $file);
        foreach ($needles as $needle) {
            assertTest(str_contains($content, $needle), "{$file} contient « {$needle} »", 'absent');
        }
    }

    // ------------------------------------------------------------- [5] Formulaires et confirmations
    echo "\n[5/6] Saisie mobile (inputmode) et confirmations de suppression...\n";

    $inputmode = [
        'app/Views/finances/transaction_form.php' => 'inputmode="decimal"',
        'app/Views/fuel/form.php'                 => 'inputmode="decimal"',
        'app/Views/maintenances/form.php'         => 'inputmode="decimal"',
    ];
    foreach ($inputmode as $file => $needle) {
        $content = readFileOrFail($base . '/' . $file);
        assertTest(str_contains($content, $needle), "{$file} : {$needle} sur les champs numériques/DZD");
    }
    foreach (['app/Views/finances/transactions.php', 'app/Views/finances/transaction_form.php', 'app/Views/fuel/form.php'] as $file) {
        $content = readFileOrFail($base . '/' . $file);
        assertTest(str_contains($content, 'class="confirm"'), "{$file} : case de confirmation espacée (.confirm)");
    }
    assertTest(str_contains(readFileOrFail($base . '/app/Views/finances/dashboard.php'), 'class="empty"'), "États vides stylés (.empty) sur le tableau de bord financier");

    // ------------------------------------------------------------- [6] Non-régression des routes
    echo "\n[6/6] Routes et libellés métier préservés...\n";

    $routes = readFileOrFail($base . '/app/Routes/web.php');
    foreach (["'/finances'", "'/finances/transactions'", "'/finances/export-bus.csv'", "'/carburant'", "'/maintenances'", "'/incidents'", "'/documents'", "'/alertes'", "'/departs'"] as $route) {
        assertTest(str_contains($routes, $route), "Route {$route} toujours déclarée");
    }
    assertTest(str_contains(readFileOrFail($base . '/app/Views/finances/transactions.php'), 'Auto — plein'), "Transactions auto : libellé « Auto — plein » préservé");
    assertTest(str_contains(readFileOrFail($base . '/app/Views/alerts/index.php'), 'critique(s)'), "Alertes : libellé « critique(s) » préservé");

    // ------------------------------------------------------------- bilan
    echo "\n=== Bilan : {$testsPassed} réussis, {$testsFailed} échoué(s) ===\n";
    if ($testsFailed === 0) {
        echo "Design SaaS Lot 8 (tokens, badges, responsive, CSP) : 100% VALIDÉ\n";
    }
    exit($testsFailed > 0 ? 1 : 0);
} catch (Throwable $e) {
    echo "\n[ERREUR FATALE] " . (new ReflectionClass($e))->getShortName() . " : {$e->getMessage()}\n";
    exit(2);
}
