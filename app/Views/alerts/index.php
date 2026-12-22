<?php
/**
 * @var App\Core\AuthUser $user
 * @var list<array<string, mixed>> $maintenance alertes de vidange
 * @var list<array<string, mixed>> $compliance alertes d'assurance, de contrôle technique et de permis
 * @var array{critical: int, warning: int, info: int, total: int} $counts
 * @var string $severity filtre
 * @var bool $canMaintenance
 * @var bool $canCompliance
 * @var array<string, string> $kindLabels
 * @var array<string, string> $severityLabels
 * @var int $intervalKm
 * @var int $warningDays
 * @var array<string, bool> $can
 */
$action = static function (array $a) use ($can): string {
    return match ($a['kind']) {
        'oil_change' => $can['maintenance'] ? '<a href="/maintenances/nouveau?bus_id=' . e($a['subject_id']) . '&amp;maintenance_type=preventive">Programmer la vidange</a>' : '',
        'insurance'  => $can['insurance'] ? '<a href="/assurances/nouveau?bus_id=' . e($a['subject_id']) . '">Enregistrer une assurance</a>' : '',
        'inspection' => $can['insurance'] ? '<a href="/controles-techniques/nouveau?bus_id=' . e($a['subject_id']) . '">Enregistrer un contrôle</a>' : '',
        'license'    => $can['driver'] ? '<a href="/chauffeurs/' . e($a['subject_id']) . '/modifier">Mettre à jour le permis</a>' : '',
        default      => '',
    };
};
$table = static function (array $alerts) use ($kindLabels, $severityLabels, $action): string {
    ob_start();
    ?>
    <div class="ds-table-wrap ds-table-alerts"><table class="ds-table ds-table-alerts">
        <thead><tr><th>Gravité</th><th>Type</th><th>Concerné</th><th>Détail</th><th>Action</th></tr></thead>
        <tbody>
            <?php foreach ($alerts as $a): ?>
                <?php $sevClass = match ($a['severity']) { 'critical' => 'ds-badge-danger', 'warning' => 'ds-badge-warning', default => 'ds-badge-info' }; ?>
                <tr>
                    <td><span class="ds-badge <?= $sevClass ?>"><strong><?= e($severityLabels[$a['severity']] ?? $a['severity']) ?></strong></span></td>
                    <td><?= e($kindLabels[$a['kind']] ?? $a['kind']) ?></td>
                    <td><?= e($a['label']) ?></td>
                    <td><?= e($a['message']) ?></td>
                    <td><?= $action($a) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
    return (string) ob_get_clean();
};
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'alerts', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Alertes du parc ⚠️',
    'icon' => '⚠️',
    'content' =>
    '<p>' .
    '<span class="ds-badge ds-badge-danger"><strong>' . e($counts['critical']) . '</strong> critique(s)</span>, ' .
    '<span class="ds-badge ds-badge-warning"><strong>' . e($counts['warning']) . '</strong> à surveiller</span>, ' .
    '<span class="ds-badge ds-badge-info"><strong>' . e($counts['info']) . '</strong> information(s).</p>',
], null) ?>

<form method="get" action="/alertes">
    <label>Gravité
        <select name="severity">
            <option value="">Toutes</option>
            <?php foreach ($severityLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $severity === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($severity !== ''): ?><a href="/alertes">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($canMaintenance): ?>
    <h2>Vidange (tous les <?= e(number_format($intervalKm, 0, ',', ' ')) ?> km)</h2>
    <p>L'échéance se calcule depuis le kilométrage de la dernière maintenance préventive terminée de chaque bus. Le compteur du bus avance à chaque plein
       et à chaque maintenance terminée.</p>
    <?php if ($maintenance === []): ?><p class="empty"><em>Aucune alerte de vidange.</em></p><?php else: ?><?= $table($maintenance) ?><?php endif; ?>
<?php endif; ?>

<?php if ($canCompliance): ?>
    <h2>Assurances, contrôles techniques et permis (échéances à <?= e($warningDays) ?> jours)</h2>
    <?php if ($compliance === []): ?><p class="empty"><em>Aucune alerte de conformité.</em></p><?php else: ?><?= $table($compliance) ?><?php endif; ?>
<?php endif; ?>
