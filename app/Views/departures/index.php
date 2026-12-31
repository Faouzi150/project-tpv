<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $routes
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $filters, int $page): string => '/departs?' . http_build_query(
    array_filter(['date_from' => $filters['date_from'], 'date_to' => $filters['date_to'], 'status' => $filters['status'],
                  'route_id' => $filters['route_id'], 'unassigned' => $filters['unassigned'], 'page' => $page], static fn ($v) => $v !== '')
);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'departures', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Mes départs 🚌',
    'icon' => '🚌',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Créer un départ',
        'variant' => 'primary',
        'icon' => '➕',
        'href' => '/departs/nouveau',
    ]) : '') .
    '<p class="ds-mt-1 ds-text-sm">
        Les départs récurrents se génèrent depuis un <a href="/services">service 🕒</a>.
    </p>',
], null) ?>

<form method="get" action="/departs">
    <label>Du
        <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>">
    </label>
    <label>Au
        <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>">
    </label>
    <label>Ligne
        <select name="route_id">
            <option value="">Toutes</option>
            <?php foreach ($routes as $r): ?>
                <option value="<?= e($r['id']) ?>"<?= $filters['route_id'] === (string) $r['id'] ? ' selected' : '' ?>><?= e($r['code']) ?></option>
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
    <label><input type="checkbox" name="unassigned" value="1"<?= $filters['unassigned'] === '1' ? ' checked' : '' ?>> Sans bus</label>
    <button type="submit">Filtrer</button>
    <a href="/departs?date_from=&amp;date_to=&amp;status=&amp;route_id=&amp;unassigned=">Toutes les dates</a>
    <a href="/departs">Réinitialiser</a>
</form>

<?php if ($result['items'] === []): ?>
    <p class="empty"><em>Aucun départ ne correspond à ces critères.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> départ(s).</p>
    <div class="table-wrap">
    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
            <tr><th>Date</th><th>Horaire</th><th>Ligne</th><th>Bus</th><th>Chauffeur principal</th><th>Statut</th><th>Actions</th></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $d): ?>
                <?php $stClass = match ($d['status']) { 'in_progress' => 'badge-warning', 'completed' => 'badge-success', 'cancelled' => 'badge-danger', 'assigned' => 'badge-info', default => 'badge-neutral' }; ?>
                <tr>
                    <td><?= e($d['day_label']) ?></td>
                    <td><strong><?= e($d['start_local']) ?></strong> → <?= e($d['end_local']) ?></td>
                    <td><?= e($d['route_code']) ?> — <?= e($d['route_name']) ?></td>
                    <td><?= $d['plate_number'] !== null ? e($d['plate_number']) : '<em>non affecté</em>' ?></td>
                    <td><?= $d['primary_driver_name'] !== null ? e($d['primary_driver_name']) : '<em>—</em>' ?></td>
                    <td><span class="badge <?= $stClass ?>"><?= e($statusLabels[$d['status']] ?? $d['status']) ?></span></td>
                    <td><a href="/departs/<?= e($d['id']) ?>">Ouvrir</a></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
    </div>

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
