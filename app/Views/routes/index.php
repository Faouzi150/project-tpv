<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $filters, int $page): string => '/lignes?' . http_build_query(
    array_filter(['q' => $filters['q'], 'status' => $filters['status'], 'page' => $page], static fn ($v) => $v !== '')
);
$hm = static fn (int $m): string => intdiv($m, 60) . ' h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'routes', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Mes lignes 🛣️',
    'icon' => '🛣️',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Créer une ligne',
        'href' => '/lignes/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/lignes">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Code ou nom">
    </label>
    <label>Statut
        <select name="status">
            <option value="">Tous</option>
            <?php foreach ($statusLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($filters['q'] !== '' || $filters['status'] !== ''): ?><a href="/lignes">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucune ligne<?= ($filters['q'] !== '' || $filters['status'] !== '') ? ' ne correspond à ces critères' : ' enregistrée pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> ligne(s).</p>
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Code</th><th>Nom</th><th>Distance</th><th>Durée</th><th>Arrêts</th><th>Statut</th><th>Actions</th></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $r): ?>
                <tr>
                    <td><strong><a href="/lignes/<?= e($r['id']) ?>"><?= e($r['code']) ?></a></strong></td>
                    <td><?= e($r['name']) ?></td>
                    <td><?= e($r['distance_km']) ?> km</td>
                    <td><?= e($hm((int) $r['duration_min'])) ?></td>
                    <td><?= e($r['stops_count']) ?></td>
                    <td><?= e($statusLabels[$r['status']] ?? $r['status']) ?></td>
                    <td>
                        <a href="/lignes/<?= e($r['id']) ?>">Voir</a>
                        <?php if ($can['edit']): ?> | <a href="/lignes/<?= e($r['id']) ?>/modifier">Modifier</a><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>

    <?php if ($result['pages'] > 1): ?>
        <nav aria-label="Pagination">
            <p>
                Page <?= e($result['page']) ?> sur <?= e($result['pages']) ?>
                <?php if ($result['page'] > 1): ?>| <a href="<?= e($pageUrl($filters, $result['page'] - 1)) ?>">Précédent</a><?php endif; ?>
                <?php if ($result['page'] < $result['pages']): ?>| <a href="<?= e($pageUrl($filters, $result['page'] + 1)) ?>">Suivant</a><?php endif; ?>
            </p>
        </nav>
    <?php endif; ?>
<?php endif; ?>
