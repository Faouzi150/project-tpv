<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $route
 * @var list<array<string, mixed>> $stops
 * @var list<array<string, mixed>> $services
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $can
 */
$hm = static fn (int $m): string => intdiv($m, 60) . ' h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'routes', 'user' => $user], null) ?>

<h1>Ligne <?= e($route['code']) ?> — <?= e($route['name']) ?></h1>

<ul>
    <li>Statut : <strong><?= e($statusLabels[$route['status']] ?? $route['status']) ?></strong></li>
    <li>Distance : <?= e($route['distance_km']) ?> km</li>
    <li>Durée : <?= e($hm((int) $route['duration_min'])) ?></li>
</ul>

<p>
    <a href="/lignes">← Toutes les lignes</a>
    <?php if ($can['edit']): ?>
        | <a href="/lignes/<?= e($route['id']) ?>/modifier">Modifier la ligne</a>
        | <a href="/lignes/<?= e($route['id']) ?>/arrets">Modifier l'itinéraire</a>
    <?php endif; ?>
</p>

<?php if ($route['status'] === 'draft' && count($stops) < 2): ?>
    <p role="status">Cette ligne est en brouillon : ajoutez au moins 2 arrêts à son itinéraire, puis passez-la en « Active » pour pouvoir créer des départs.</p>
<?php endif; ?>

<h2>Itinéraire</h2>
<?php if ($stops === []): ?>
    <p><em>Aucun arrêt pour le moment.</em></p>
<?php else: ?>
    <table border="1" cellpadding="6" cellspacing="0">
        <thead><tr><th>N°</th><th>Arrêt</th><th>Ville</th><th>Délai depuis le départ</th><th>Distance depuis le départ</th></tr></thead>
        <tbody>
            <?php foreach ($stops as $s): ?>
                <tr>
                    <td><?= e($s['stop_order']) ?></td>
                    <td><strong><?= e($s['name']) ?></strong></td>
                    <td><?= e($s['city']) ?></td>
                    <td><?= e($hm((int) $s['offset_minutes'])) ?></td>
                    <td><?= e($s['distance_from_start_km']) ?> km</td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php if ($can['viewService']): ?>
    <h2>Services de cette ligne</h2>
    <?php if ($can['createService']): ?>
        <p><a href="/services/nouveau">+ Créer un service</a></p>
    <?php endif; ?>
    <?php if ($services === []): ?>
        <p><em>Aucun service.</em></p>
    <?php else: ?>
        <ul>
            <?php foreach ($services as $svc): ?>
                <li>
                    <a href="/services/<?= e($svc['id']) ?>"><?= e($svc['name']) ?></a>
                    — départ à <?= e(substr((string) $svc['departure_time'], 0, 5)) ?>
                    <?= (int) $svc['is_active'] === 1 ? '' : '(inactif)' ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php endif; ?>
