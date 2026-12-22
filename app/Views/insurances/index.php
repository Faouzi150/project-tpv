<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $buses
 * @var array<string, string> $statusLabels
 * @var string $soon date dans 30 jours
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $f, int $page): string => '/assurances?' . http_build_query(array_filter($f + ['page' => $page], static fn ($v) => $v !== ''));
$hasFilter = implode('', $filters) !== '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'insurances', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Assurances 🛡️',
    'icon' => '🛡️',
    'content' =>
    '<p>' .
    ($can['create'] ? '<a href="/assurances/nouveau" class="ds-btn ds-btn-primary">+ Ajouter une police 🛡️</a> · ' : '') .
    '<a href="/assurances?expires_before=' . e($soon) . '" class="ds-btn ds-btn-secondary">Échéances sous 30 jours ⏰</a>' .
    '</p>',
], null) ?>

<form method="get" action="/assurances">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Assureur, n° de police, plaque">
    </label>
    <label>Bus
        <select name="bus_id">
            <option value="">Tous</option>
            <?php foreach ($buses as $b): ?>
                <option value="<?= e($b['id']) ?>"<?= $filters['bus_id'] === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Statut
        <select name="status">
            <option value="">Tous</option>
            <?php foreach ($statusLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Échéance avant le
        <input type="date" name="expires_before" value="<?= e($filters['expires_before']) ?>">
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($hasFilter): ?><a href="/assurances">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucune police<?= $hasFilter ? ' ne correspond à ces critères' : ' enregistrée pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> police(s).</p>
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Bus</th><th>Assureur</th><th>N° de police</th><th>Début</th><th>Échéance</th><th>Prime (DZD)</th><th>Statut</th><?php if ($can['edit']): ?><th>Actions</th><?php endif; ?></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $p): ?>
                <tr>
                    <td><strong><?= e($p['plate_number']) ?></strong></td>
                    <td><?= e($p['insurer']) ?></td>
                    <td><?= e($p['policy_number']) ?></td>
                    <td><?= e($p['starts_on']) ?></td>
                    <td>
                        <?= e($p['expires_on']) ?>
                        <?php if ($p['days_left'] !== null && $p['status'] === 'active'): ?>
                            <?php if ($p['days_left'] < 0): ?><strong>— EXPIRÉE depuis <?= e(-$p['days_left']) ?> j</strong>
                            <?php elseif ($p['days_left'] <= 30): ?><strong>— dans <?= e($p['days_left']) ?> j</strong><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td><?= $p['premium_amount'] !== null ? e(number_format((float) $p['premium_amount'], 2, ',', ' ')) : '' ?></td>
                    <td><?= e($statusLabels[$p['status']] ?? $p['status']) ?></td>
                    <?php if ($can['edit']): ?><td><a href="/assurances/<?= e($p['id']) ?>/modifier">Modifier</a></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($result['pages'] > 1): ?>
        <nav aria-label="Pagination"><p>Page <?= e($result['page']) ?> sur <?= e($result['pages']) ?>
            <?php if ($result['page'] > 1): ?>| <a href="<?= e($pageUrl($filters, $result['page'] - 1)) ?>">Précédent</a><?php endif; ?>
            <?php if ($result['page'] < $result['pages']): ?>| <a href="<?= e($pageUrl($filters, $result['page'] + 1)) ?>">Suivant</a><?php endif; ?></p></nav>
    <?php endif; ?>
<?php endif; ?>
