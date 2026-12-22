<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $buses
 * @var array<string, string> $resultLabels
 * @var string $soon
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $f, int $page): string => '/controles-techniques?' . http_build_query(array_filter($f + ['page' => $page], static fn ($v) => $v !== ''));
$hasFilter = implode('', $filters) !== '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'inspections', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Contrôles techniques 🔍',
    'icon' => '🔍',
    'content' =>
    '<p>' .
    ($can['create'] ? '<a href="/controles-techniques/nouveau" class="ds-btn ds-btn-primary">+ Ajouter un contrôle 🔍</a> · ' : '') .
    '<a href="/controles-techniques?due_before=' . e($soon) . '" class="ds-btn ds-btn-secondary">Échéances sous 30 jours ⏰</a>' .
    '</p>',
], null) ?>

<form method="get" action="/controles-techniques">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Centre, plaque">
    </label>
    <label>Bus
        <select name="bus_id">
            <option value="">Tous</option>
            <?php foreach ($buses as $b): ?>
                <option value="<?= e($b['id']) ?>"<?= $filters['bus_id'] === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Résultat
        <select name="result">
            <option value="">Tous</option>
            <?php foreach ($resultLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['result'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Échéance avant le
        <input type="date" name="due_before" value="<?= e($filters['due_before']) ?>">
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($hasFilter): ?><a href="/controles-techniques">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucun contrôle<?= $hasFilter ? ' ne correspond à ces critères' : ' enregistré pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> contrôle(s).</p>
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Bus</th><th>Date du contrôle</th><th>Prochaine échéance</th><th>Résultat</th><th>Centre</th><th>Coût (DZD)</th><?php if ($can['edit']): ?><th>Actions</th><?php endif; ?></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $c): ?>
                <tr>
                    <td><strong><?= e($c['plate_number']) ?></strong></td>
                    <td><?= e($c['inspected_on']) ?></td>
                    <td>
                        <?= e($c['next_due_on']) ?>
                        <?php if ($c['days_left'] !== null): ?>
                            <?php if ($c['days_left'] < 0): ?><strong>— EXPIRÉ depuis <?= e(-$c['days_left']) ?> j</strong>
                            <?php elseif ($c['days_left'] <= 30): ?><strong>— dans <?= e($c['days_left']) ?> j</strong><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td><?= e($resultLabels[$c['result']] ?? $c['result']) ?></td>
                    <td><?= e($c['center']) ?></td>
                    <td><?= $c['cost'] !== null ? e(number_format((float) $c['cost'], 2, ',', ' ')) : '' ?></td>
                    <?php if ($can['edit']): ?><td><a href="/controles-techniques/<?= e($c['id']) ?>/modifier">Modifier</a></td><?php endif; ?>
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
