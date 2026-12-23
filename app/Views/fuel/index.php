<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters date_from et date_to toujours renseignées
 * @var array{fills: int, liters: float, amount: float, km: int|null, l_per_100km: float|null} $summary
 * @var bool $busSelected
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $drivers
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $f, int $page): string => '/carburant?' . http_build_query(array_filter($f + ['page' => $page], static fn ($v) => $v !== ''));
$money = static fn (float $v): string => number_format($v, 2, ',', ' ');
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'fuel', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Carburant ⛽',
    'icon' => '⛽',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Enregistrer un plein',
        'href' => '/carburant/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/carburant">
    <label>Du <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
    <label>Au <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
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
    <button type="submit">Filtrer</button>
</form>

<section>
    <h2>Synthèse de la période</h2>
    <ul>
        <li>Pleins : <strong><?= e($summary['fills']) ?></strong> — litres : <strong><?= e(number_format($summary['liters'], 2, ',', ' ')) ?></strong> — montant : <strong><?= e($money($summary['amount'])) ?> DZD</strong></li>
        <?php if ($busSelected): ?>
            <li>Consommation :
                <?php if ($summary['l_per_100km'] !== null): ?>
                    <strong><?= e(number_format($summary['l_per_100km'], 2, ',', ' ')) ?> L/100 km</strong> sur <?= e(number_format((int) $summary['km'], 0, ',', ' ')) ?> km (pleins faits « à ras »)
                <?php else: ?>
                    <em>non calculable (il faut au moins 2 pleins avec kilométrage sur la période)</em>
                <?php endif; ?>
            </li>
        <?php endif; ?>
    </ul>
</section>

<?php if ($result['items'] === []): ?>
    <p class="empty"><em>Aucun plein sur cette période.</em></p>
<?php else: ?>
    <div class="table-wrap">
    <div class="ds-table-wrap"><table class="ds-table">
        <thead>
            <tr><th>Date</th><th>Bus</th><th>Chauffeur</th><th>Litres</th><th>Prix unitaire</th><th>Total (DZD)</th><th>Kilométrage</th><th>Station</th><?php if ($can['edit']): ?><th>Actions</th><?php endif; ?></tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $f): ?>
                <tr>
                    <td><?= e($f['filled_local']) ?></td>
                    <td><strong><?= e($f['plate_number']) ?></strong></td>
                    <td><?= e($f['driver_name']) ?></td>
                    <td class="num"><?= e(number_format((float) $f['liters'], 2, ',', ' ')) ?></td>
                    <td class="num"><?= e(number_format((float) $f['unit_price'], 3, ',', ' ')) ?></td>
                    <td class="num"><?= e($money((float) $f['total_amount'])) ?></td>
                    <td class="num"><?= $f['mileage_km'] !== null ? e(number_format((int) $f['mileage_km'], 0, ',', ' ')) . ' km' : '' ?></td>
                    <td><?= e($f['station']) ?></td>
                    <?php if ($can['edit']): ?><td><a href="/carburant/<?= e($f['id']) ?>/modifier">Modifier</a></td><?php endif; ?>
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
