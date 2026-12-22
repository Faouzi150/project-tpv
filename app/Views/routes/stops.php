<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $route
 * @var list<array<string, string>> $rows lignes de l'éditeur (position, stop_id, offset_minutes, distance_km)
 * @var list<array<string, mixed>> $stopsList arrêts de l'entreprise
 * @var array<string, string> $errors
 * @var int $moreRows
 * @var int $maxStops
 */
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'routes', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Itinéraire de la ligne ' . e($route['code']) . ' 🗺️',
    'icon' => '🗺️',
    'subtitle' => e($route['name']) . ' — durée totale ' . e($route['duration_min']) . ' min, distance totale ' . e($route['distance_km']) . ' km.',
    'content' => '',
], null) ?>

<p>
    <?= e($route['name']) ?> — durée totale <?= e($route['duration_min']) ?> min, distance totale <?= e($route['distance_km']) ?> km.
</p>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<?php if ($stopsList === []): ?>
    <p>Aucun arrêt n'existe encore : <a href="/arrets/nouveau">créez d'abord des arrêts</a>.</p>
<?php else: ?>
    <p>
        Remplissez les arrêts dans l'ordre du trajet (2 au minimum, <?= e($maxStops) ?> au maximum). Le premier arrêt est le point de départ :
        délai 0 et distance 0. Les délais et distances sont comptés depuis le départ et doivent croître ; le dernier arrêt ne peut pas
        dépasser la durée ni la distance de la ligne. Pour changer l'ordre, modifiez la colonne « Position ». Les lignes sans arrêt sont ignorées.
    </p>

    <form method="post" action="/lignes/<?= e($route['id']) ?>/arrets">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="PUT">

        <table border="1" cellpadding="6" cellspacing="0">
            <thead>
                <tr><th>Position</th><th>Arrêt</th><th>Délai depuis le départ (min)</th><th>Distance depuis le départ (km)</th></tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $i => $r): ?>
                    <tr>
                        <td><input type="number" name="stops[<?= e($i) ?>][position]" min="1" max="999" step="1" aria-label="Position de la ligne <?= e($i + 1) ?>" value="<?= e($r['position']) ?>"></td>
                        <td>
                            <select name="stops[<?= e($i) ?>][stop_id]" aria-label="Arrêt de la ligne <?= e($i + 1) ?>">
                                <option value="">— Aucun —</option>
                                <?php foreach ($stopsList as $s): ?>
                                    <option value="<?= e($s['id']) ?>"<?= (string) $s['id'] === $r['stop_id'] ? ' selected' : '' ?>><?= e($s['name']) ?> (<?= e($s['city']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><input type="number" name="stops[<?= e($i) ?>][offset_minutes]" min="0" max="65535" step="1" aria-label="Délai de la ligne <?= e($i + 1) ?>" value="<?= e($r['offset_minutes']) ?>"></td>
                        <td><input type="number" name="stops[<?= e($i) ?>][distance_km]" min="0" max="999999.99" step="0.01" aria-label="Distance de la ligne <?= e($i + 1) ?>" value="<?= e($r['distance_km']) ?>"></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <p>
            <button type="submit">Enregistrer l'itinéraire</button>
            <a href="/lignes/<?= e($route['id']) ?>">Annuler</a>
            <?php if ($moreRows > count($rows)): ?>
                | <a href="/lignes/<?= e($route['id']) ?>/arrets?rows=<?= e($moreRows) ?>">Afficher 5 lignes de plus</a>
            <?php endif; ?>
        </p>
    </form>
<?php endif; ?>
