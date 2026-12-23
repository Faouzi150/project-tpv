<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $filters, int $page): string => '/arrets?' . http_build_query(
    array_filter(['q' => $filters['q'], 'city' => $filters['city'], 'page' => $page], static fn ($v) => $v !== '')
);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'stops', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Mes arrêts 🚏',
    'icon' => '🚏',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Ajouter un arrêt',
        'href' => '/arrets/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/arrets">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nom, ville, adresse">
    </label>
    <label>Ville
        <input type="text" name="city" value="<?= e($filters['city']) ?>">
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($filters['q'] !== '' || $filters['city'] !== ''): ?>
        <a href="/arrets">Réinitialiser</a>
    <?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucun arrêt<?= ($filters['q'] !== '' || $filters['city'] !== '') ? ' ne correspond à ces critères' : ' enregistré pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> arrêt(s).</p>
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr>
                <th>Nom</th>
                <th>Ville</th>
                <th>Adresse</th>
                <th>Coordonnées</th>
                <th>Lignes</th>
                <?php if ($can['edit']): ?><th>Actions</th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $s): ?>
                <tr>
                    <td><strong><?= e($s['name']) ?></strong></td>
                    <td><?= e($s['city']) ?></td>
                    <td><?= e($s['address']) ?></td>
                    <td><?= $s['latitude'] !== null ? e($s['latitude']) . ' ; ' . e($s['longitude']) : '' ?></td>
                    <td><?= e($s['routes_count']) ?></td>
                    <?php if ($can['edit']): ?>
                        <td><a href="/arrets/<?= e($s['id']) ?>/modifier">Modifier</a></td>
                    <?php endif; ?>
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
