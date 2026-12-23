<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $routes
 * @var array<int, string> $weekdays
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $filters, int $page): string => '/services?' . http_build_query(
    array_filter(['q' => $filters['q'], 'route_id' => $filters['route_id'], 'is_active' => $filters['is_active'], 'page' => $page], static fn ($v) => $v !== '')
);
$short = static function (?string $csv) use ($weekdays): string {
    if ($csv === null || $csv === '') {
        return '';
    }
    return implode(', ', array_map(static fn (string $d): string => mb_substr($weekdays[(int) $d] ?? $d, 0, 3), explode(',', $csv)));
};
$hasFilter = $filters['q'] !== '' || $filters['route_id'] !== '' || $filters['is_active'] !== '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'services', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Mes services 🕒',
    'icon' => '🕒',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Créer un service',
        'href' => '/services/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/services">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nom du service">
    </label>
    <label>Ligne
        <select name="route_id">
            <option value="">Toutes</option>
            <?php foreach ($routes as $r): ?>
                <option value="<?= e($r['id']) ?>"<?= $filters['route_id'] === (string) $r['id'] ? ' selected' : '' ?>><?= e($r['code']) ?> — <?= e($r['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>État
        <select name="is_active">
            <option value="">Tous</option>
            <option value="1"<?= $filters['is_active'] === '1' ? ' selected' : '' ?>>Actifs</option>
            <option value="0"<?= $filters['is_active'] === '0' ? ' selected' : '' ?>>Inactifs</option>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($hasFilter): ?><a href="/services">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucun service<?= $hasFilter ? ' ne correspond à ces critères' : ' enregistré pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> service(s).</p>
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Service</th><th>Ligne</th><th>Heure</th><th>Jours</th><th>Validité</th><th>État</th><th>Actions</th></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $s): ?>
                <tr>
                    <td><strong><a href="/services/<?= e($s['id']) ?>"><?= e($s['name']) ?></a></strong></td>
                    <td><?= e($s['route_code']) ?> — <?= e($s['route_name']) ?></td>
                    <td><?= e(substr((string) $s['departure_time'], 0, 5)) ?></td>
                    <td><?= e($short($s['weekdays'])) ?></td>
                    <td>du <?= e($s['valid_from']) ?><?= $s['valid_to'] !== null ? ' au ' . e($s['valid_to']) : '' ?></td>
                    <td><?= (int) $s['is_active'] === 1 ? 'Actif' : 'Inactif' ?></td>
                    <td>
                        <a href="/services/<?= e($s['id']) ?>">Voir</a>
                        <?php if ($can['edit']): ?> | <a href="/services/<?= e($s['id']) ?>/modifier">Modifier</a><?php endif; ?>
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
