<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array{used: int, limit: int|null} $quota
 * @var string|null $plan
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 * @var array<string, string> $fuelLabels
 */
$pageUrl = static fn (array $filters, int $page): string => '/bus?' . http_build_query(
    array_filter(['q' => $filters['q'], 'status' => $filters['status'], 'page' => $page], static fn ($v) => $v !== '')
);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'bus', 'user' => $user], null) ?>

<h1>Bus</h1>

<p>
    Bus utilisés : <strong><?= e($quota['used']) ?> / <?= $quota['limit'] === null ? 'illimité' : e($quota['limit']) ?></strong>
    <?php if ($plan !== null): ?>(formule <?= e($plan) ?>)<?php endif; ?>
</p>

<?php if ($can['create']): ?>
    <p><a href="/bus/nouveau">+ Ajouter un bus</a></p>
<?php endif; ?>

<form method="get" action="/bus">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Plaque, n° de flotte, marque, modèle">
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
    <?php if ($filters['q'] !== '' || $filters['status'] !== ''): ?>
        <a href="/bus">Réinitialiser</a>
    <?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucun bus<?= ($filters['q'] !== '' || $filters['status'] !== '') ? ' ne correspond à ces critères' : ' enregistré pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> bus.</p>
    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
            <tr>
                <th>Plaque</th>
                <th>N° de flotte</th>
                <th>Marque / modèle</th>
                <th>Année</th>
                <th>Places</th>
                <th>Carburant</th>
                <th>Kilométrage</th>
                <th>Statut</th>
                <?php if ($can['edit']): ?><th>Actions</th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $bus): ?>
                <tr>
                    <td><strong><?= e($bus['plate_number']) ?></strong></td>
                    <td><?= e($bus['fleet_number']) ?></td>
                    <td><?= e(trim((string) $bus['brand'] . ' ' . (string) $bus['model'])) ?></td>
                    <td><?= e($bus['manufacture_year']) ?></td>
                    <td><?= e($bus['seats']) ?></td>
                    <td><?= e($fuelLabels[$bus['fuel_type']] ?? $bus['fuel_type']) ?></td>
                    <td><?= e(number_format((int) $bus['mileage_km'], 0, ',', ' ')) ?> km</td>
                    <td><?= e($statusLabels[$bus['status']] ?? $bus['status']) ?></td>
                    <?php if ($can['edit']): ?>
                        <td><a href="/bus/<?= e($bus['id']) ?>/modifier">Modifier</a></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($result['pages'] > 1): ?>
        <nav aria-label="Pagination">
            <p>
                Page <?= e($result['page']) ?> sur <?= e($result['pages']) ?>
                <?php if ($result['page'] > 1): ?>
                    | <a href="<?= e($pageUrl($filters, $result['page'] - 1)) ?>">Précédent</a>
                <?php endif; ?>
                <?php if ($result['page'] < $result['pages']): ?>
                    | <a href="<?= e($pageUrl($filters, $result['page'] + 1)) ?>">Suivant</a>
                <?php endif; ?>
            </p>
        </nav>
    <?php endif; ?>
<?php endif; ?>
