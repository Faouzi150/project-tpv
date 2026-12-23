<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $buses
 * @var array<string, string> $typeLabels
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $f, int $page): string => '/maintenances?' . http_build_query(array_filter($f + ['page' => $page], static fn ($v) => $v !== ''));
$hasFilter = implode('', $filters) !== '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'maintenance', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Maintenance 🔧',
    'icon' => '🔧',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Programmer une maintenance',
        'href' => '/maintenances/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/maintenances">
    <label>Bus
        <select name="bus_id">
            <option value="">Tous</option>
            <?php foreach ($buses as $b): ?>
                <option value="<?= e($b['id']) ?>"<?= $filters['bus_id'] === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Type
        <select name="type">
            <option value="">Tous</option>
            <?php foreach ($typeLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['type'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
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
    <label>Du <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
    <label>Au <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
    <button type="submit">Filtrer</button>
    <?php if ($hasFilter): ?><a href="/maintenances">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p class="empty"><em>Aucune maintenance<?= $hasFilter ? ' ne correspond à ces critères' : ' enregistrée pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> maintenance(s).</p>
    <div class="table-wrap">
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Bus</th><th>Type</th><th>Début</th><th>Fin</th><th>Bloque le bus</th><th>Kilométrage</th><th>Coût (DZD)</th><th>Statut</th><th>Actions</th></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $m): ?>
                <?php $stClass = match ($m['status']) { 'in_progress' => 'badge-warning', 'done' => 'badge-success', 'cancelled' => 'badge-danger', default => 'badge-info' }; ?>
                <tr>
                    <td><strong><?= e($m['plate_number']) ?></strong></td>
                    <td><?= $m['maintenance_type'] === 'preventive' ? 'Préventive' : 'Corrective' ?></td>
                    <td><?= e($m['start_local']) ?></td>
                    <td><?= $m['end_local'] !== '' ? e($m['end_local']) : '<em>sans fin</em>' ?></td>
                    <td><?= (int) $m['blocks_bus'] === 1 ? 'Oui' : 'Non' ?></td>
                    <td class="num"><?= $m['mileage_km'] !== null ? e(number_format((int) $m['mileage_km'], 0, ',', ' ')) . ' km' : '' ?></td>
                    <td class="num"><?= e(number_format((float) $m['cost'], 2, ',', ' ')) ?></td>
                    <td><span class="badge <?= $stClass ?>"><?= e($statusLabels[$m['status']] ?? $m['status']) ?></span></td>
                    <td><a href="/maintenances/<?= e($m['id']) ?>">Ouvrir</a></td>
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
