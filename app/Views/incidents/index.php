<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var bool $all vrai : voit tous les incidents ; faux : uniquement ceux qui le concernent (incidents.view_own)
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $drivers
 * @var array<string, string> $typeLabels
 * @var array<string, string> $severityLabels
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $f, int $page): string => '/incidents?' . http_build_query(array_filter($f + ['page' => $page], static fn ($v) => $v !== ''));
$hasFilter = implode('', $filters) !== '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'incidents', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => $all ? 'Incidents 🚨' : 'Mes incidents 🚨',
    'icon' => '🚨',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Déclarer un incident',
        'href' => '/incidents/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/incidents">
    <label>Statut
        <select name="status">
            <option value="">Tous</option>
            <?php foreach ($statusLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Gravité
        <select name="severity">
            <option value="">Toutes</option>
            <?php foreach ($severityLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['severity'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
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
    <?php if ($all): ?>
        <label>Bus
            <select name="bus_id">
                <option value="">Tous</option>
                <?php foreach ($buses as $b): ?>
                    <option value="<?= e($b['id']) ?>"<?= $filters['bus_id'] === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Chauffeur
            <select name="driver_id">
                <option value="">Tous</option>
                <?php foreach ($drivers as $d): ?>
                    <option value="<?= e($d['id']) ?>"<?= $filters['driver_id'] === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['last_name']) ?> <?= e($d['first_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php endif; ?>
    <label><input type="checkbox" name="active" value="1"<?= $filters['active'] === '1' ? ' checked' : '' ?>> Ouverts ou en cours</label>
    <label>Du <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
    <label>Au <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
    <button type="submit">Filtrer</button>
    <?php if ($hasFilter): ?><a href="/incidents">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p class="empty"><em>Aucun incident<?= $hasFilter ? ' ne correspond à ces critères' : ' enregistré' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> incident(s).</p>
    <div class="table-wrap">
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Date</th><th>Type</th><th>Gravité</th><th>Bus</th><th>Chauffeur</th><th>Statut</th><th>Actions</th></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $i): ?>
                <?php $sevClass = match ($i['severity']) { 'critical' => 'badge-critical', 'major' => 'badge-warning', default => 'badge-info' }; ?>
                <?php $stClass = match ($i['status']) { 'in_progress' => 'badge-info', 'resolved' => 'badge-success', 'closed' => 'badge-neutral', default => 'badge-warning' }; ?>
                <tr>
                    <td><?= e($i['when_local']) ?></td>
                    <td><?= e($typeLabels[$i['type']] ?? $i['type']) ?></td>
                    <td><span class="badge <?= $sevClass ?>"><strong><?= e($severityLabels[$i['severity']] ?? $i['severity']) ?></strong></span></td>
                    <td><?= e($i['plate_number']) ?></td>
                    <td><?= e($i['driver_name']) ?></td>
                    <td><span class="badge <?= $stClass ?>"><?= e($statusLabels[$i['status']] ?? $i['status']) ?></span></td>
                    <td><a href="/incidents/<?= e($i['id']) ?>">Ouvrir</a></td>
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
