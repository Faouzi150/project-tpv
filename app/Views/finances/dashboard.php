<?php
/**
 * Tableau de bord financier (Lot 7, Partie 2) : KPIs en DZD, série mensuelle Recettes/Dépenses,
 * répartition par catégorie, rentabilité par bus et par ligne. Graphiques en SVG générés côté
 * serveur : aucune dépendance externe, fonctionne hors ligne (la CSP interdit tout CSS/JS inline).
 *
 * @var App\Core\AuthUser $user
 * @var array<string, bool> $can
 * @var array{from: ?string, to: ?string, month: string} $period
 * @var array<string, mixed> $overview
 * @var list<array<string, mixed>> $byBus
 * @var list<array<string, mixed>> $byRoute
 * @var list<array<string, mixed>> $byCategory
 * @var list<array<string, mixed>> $monthly
 */
use App\Repositories\FinanceRepository;

$fmtDate = static function (?string $d): string {
    if ($d === null || $d === '') {
        return '…';
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt !== false ? $dt->format('d/m/Y') : $d;
};
$periodLabel = $period['from'] !== null && $period['to'] !== null
    ? 'du ' . $fmtDate($period['from']) . ' au ' . $fmtDate($period['to'])
    : 'toute la période';
$query = http_build_query(array_filter([
    'date_from' => $period['from'],
    'date_to'   => $period['to'],
], static fn ($v): bool => $v !== null && $v !== ''));

// Mini graphique mensuel (SVG) : barres Recettes (vert) vs Dépenses (rouge).
$svgW = 720;
$svgH = 240;
$padBottom = 30;
$plotH = $svgH - $padBottom - 12;
$baseY = $svgH - $padBottom;
$nMonths = count($monthly);
$maxVal = 0.0;
foreach ($monthly as $m) {
    $maxVal = max($maxVal, (float) $m['income'], (float) $m['expense']);
}
$slot = $nMonths > 0 ? ($svgW - 8) / $nMonths : 0.0;
$barW = max(3.0, $slot * 0.30);
$labelEvery = $nMonths <= 12 ? 1 : (int) ceil($nMonths / 12);

// Barres horizontales des catégories (largeur relative au maximum de son type).
$maxByType = ['income' => 0.0, 'expense' => 0.0];
foreach ($byCategory as $c) {
    $maxByType[$c['type']] = max($maxByType[$c['type']], (float) $c['amount']);
}
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'finances', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Finances 💰',
    'icon' => '💰',
    'content' =>
    '<p>' .
    ($can['view'] ? '<a href="/finances/transactions">📋 Transactions</a> | ' : '') .
    ($can['view'] ? '<a href="/finances/categories">📂 Catégories</a> | ' : '') .
    ($can['create'] ? '<a href="/finances/transactions/nouveau" class="ds-btn ds-btn-primary">+ Nouvelle transaction 💵</a> | ' : '') .
    ($user->roleCode() === 'company_admin' ? '<a href="/utilisateurs?role=accountant">👥 Utilisateurs comptables</a> | ' : '') .
    '</p>',
], null) ?>

<form method="get" action="/finances">
    <p>
        <label>Mois <input type="month" name="month" value="<?= e($period['month']) ?>"></label>
        <label>Du <input type="date" name="date_from" value="<?= e($period['from'] ?? '') ?>"></label>
        <label>Au <input type="date" name="date_to" value="<?= e($period['to'] ?? '') ?>"></label>
        <button type="submit">Afficher</button>
        <a href="/finances">Mois en cours</a>
    </p>
    <p>Période affichée : <strong><?= e($periodLabel) ?></strong> (le mois prime sur les dates si les deux sont remplis).</p>
</form>

<h2>Indicateurs clés</h2>
<div class="table-wrap"><table border="1">
    <tbody>
        <tr><th scope="row">Recettes</th><td class="num"><?= e(FinanceRepository::formatDzd((float) $overview['income'])) ?> (<?= e((int) $overview['income_count']) ?> opération(s))</td></tr>
        <tr><th scope="row">Dépenses</th><td class="num"><?= e(FinanceRepository::formatDzd((float) $overview['expense'])) ?> (<?= e((int) $overview['expense_count']) ?> opération(s))</td></tr>
        <tr><th scope="row">Résultat net (recettes − dépenses)</th><td><strong><?= e(FinanceRepository::formatDzd((float) $overview['net'])) ?></strong></td></tr>
        <tr><th scope="row">Marge</th><td class="num"><?= e(FinanceRepository::formatMargin($overview['margin_pct'])) ?></td></tr>
        <tr><th scope="row">Kilométrage parcouru (pleins)</th><td class="num"><?= $overview['km'] !== null ? e(number_format((float) $overview['km'], 0, ',', ' ')) . ' km' : '—' ?></td></tr>
        <tr><th scope="row">Coût au kilomètre</th><td class="num"><?= e(FinanceRepository::formatCostPerKm($overview['cost_per_km'])) ?></td></tr>
    </tbody>
</table></div>

<h2>Recettes et dépenses par mois</h2>
<?php if ($nMonths === 0): ?>
    <p class="empty">Aucune transaction sur la période.</p>
<?php else: ?>
    <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" width="720" height="240" role="img" aria-label="Graphique mensuel des recettes et des dépenses">
        <line x1="4" y1="<?= $baseY ?>" x2="<?= $svgW - 4 ?>" y2="<?= $baseY ?>" stroke="#555555" stroke-width="1"/>
        <?php foreach ($monthly as $i => $m): ?>
            <?php
            $incH = $maxVal > 0 ? (float) $m['income'] / $maxVal * $plotH : 0.0;
            $expH = $maxVal > 0 ? (float) $m['expense'] / $maxVal * $plotH : 0.0;
            $xInc = 4 + $i * $slot + $slot * 0.10;
            $xExp = $xInc + $barW + $slot * 0.06;
            ?>
            <?php if ($incH > 0): ?><rect x="<?= round($xInc, 1) ?>" y="<?= round($baseY - $incH, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round($incH, 1) ?>" fill="#177245"><title><?= e($m['month']) ?> — Recettes : <?= e(FinanceRepository::formatDzd((float) $m['income'])) ?></title></rect><?php endif; ?>
            <?php if ($expH > 0): ?><rect x="<?= round($xExp, 1) ?>" y="<?= round($baseY - $expH, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round($expH, 1) ?>" fill="#b42318"><title><?= e($m['month']) ?> — Dépenses : <?= e(FinanceRepository::formatDzd((float) $m['expense'])) ?></title></rect><?php endif; ?>
            <?php if ($i % $labelEvery === 0): ?><text x="<?= round(4 + $i * $slot + $slot / 2, 1) ?>" y="<?= $svgH - 12 ?>" font-size="10" text-anchor="middle"><?= e(substr((string) $m['month'], 5, 2) . '/' . substr((string) $m['month'], 2, 2)) ?></text><?php endif; ?>
        <?php endforeach; ?>
    </svg>
    <p><svg width="12" height="12"><rect width="12" height="12" fill="#177245"/></svg> Recettes
       <svg width="12" height="12"><rect width="12" height="12" fill="#b42318"/></svg> Dépenses</p>

    <div class="table-wrap"><table border="1">
        <thead><tr><th>Mois</th><th>Recettes</th><th>Dépenses</th><th>Résultat net</th></tr></thead>
        <tbody>
        <?php foreach ($monthly as $m): ?>
            <tr>
                <td><?= e($m['month']) ?></td>
                <td class="num"><?= e(FinanceRepository::formatDzd((float) $m['income'])) ?></td>
                <td class="num"><?= e(FinanceRepository::formatDzd((float) $m['expense'])) ?></td>
                <td class="num"><?= e(FinanceRepository::formatDzd((float) $m['net'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>

<h2>Répartition par catégorie</h2>
<?php if ($byCategory === []): ?>
    <p class="empty">Aucune transaction sur la période.</p>
<?php else: ?>
    <div class="table-wrap"><table border="1">
        <thead><tr><th>Catégorie</th><th>Type</th><th>Montant</th><th>Opérations</th><th>Part du type</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($byCategory as $c): ?>
            <?php $w = $maxByType[$c['type']] > 0 ? round((float) $c['amount'] / $maxByType[$c['type']] * 160, 1) : 0.0; ?>
            <tr>
                <td><?= e($c['name']) ?></td>
                <td><span class="ds-badge ds-badge-<?= $c['type'] === 'income' ? 'success' : 'danger' ?>"><?= $c['type'] === 'income' ? 'Recette' : 'Dépense' ?></span></td>
                <td class="num"><?= e(FinanceRepository::formatDzd((float) $c['amount'])) ?></td>
                <td class="num"><?= e((int) $c['tx_count']) ?></td>
                <td class="num"><?= e(FinanceRepository::formatMargin($c['share_pct'])) ?></td>
                <td><svg width="160" height="12" viewBox="0 0 160 12" aria-hidden="true"><rect x="0" y="2" width="<?= $w ?>" height="8" fill="<?= $c['type'] === 'income' ? '#177245' : '#b42318' ?>"/></svg></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>

<h2>Rentabilité par bus</h2>
<p><a href="/finances/export-bus.csv<?= $query !== '' ? '?' . e($query) : '' ?>">Exporter le bilan par bus (CSV)</a></p>
<div class="table-wrap"><table border="1">
    <thead>
        <tr>
            <th>Bus</th><th>Recettes</th><th>Carburant</th><th>Maintenance</th><th>Autres dépenses</th>
            <th>Dépenses totales</th><th>Résultat net</th><th>Marge</th><th>Km</th><th>L/100 km</th><th>Coût/km</th><th>Pleins</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($byBus as $b): ?>
        <tr>
            <td><?= e($b['plate_number']) ?><?= $b['fleet_number'] !== null && $b['fleet_number'] !== '' ? ' (' . e($b['fleet_number']) . ')' : '' ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $b['income'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $b['fuel'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $b['maintenance'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $b['other_expense'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $b['expenses'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $b['net'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatMargin($b['margin_pct'])) ?></td>
            <td class="num"><?= $b['km'] !== null ? e(number_format((float) $b['km'], 0, ',', ' ')) : '—' ?></td>
            <td class="num"><?= $b['l_per_100km'] !== null ? e(number_format((float) $b['l_per_100km'], 2, ',', ' ')) : '—' ?></td>
            <td class="num"><?= e(FinanceRepository::formatCostPerKm($b['cost_per_km'])) ?></td>
            <td class="num"><?= e((int) $b['fuel_fills']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<p>Les recettes par bus ne comptent que les transactions manuelles affectées au bus ; les dépenses de carburant et de maintenance proviennent des pleins et interventions liées.</p>

<h2>Rentabilité par ligne</h2>
<p><a href="/finances/export-lignes.csv<?= $query !== '' ? '?' . e($query) : '' ?>">Exporter le bilan par ligne (CSV)</a></p>
<div class="table-wrap"><table border="1">
    <thead>
        <tr><th>Ligne</th><th>Départs</th><th>Recettes</th><th>Dépenses</th><th>Résultat net</th><th>Marge</th><th>Net / départ</th></tr>
    </thead>
    <tbody>
    <?php foreach ($byRoute as $r): ?>
        <tr>
            <td><?= e($r['code']) ?> — <?= e($r['name']) ?></td>
            <td class="num"><?= e((int) $r['departures']) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $r['income'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $r['expenses'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatDzd((float) $r['net'])) ?></td>
            <td class="num"><?= e(FinanceRepository::formatMargin($r['margin_pct'])) ?></td>
            <td class="num"><?= $r['net_per_departure'] !== null ? e(FinanceRepository::formatDzd((float) $r['net_per_departure'])) : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
