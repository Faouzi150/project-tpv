<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $service (avec 'days')
 * @var array<string, mixed> $route
 * @var array<int, string> $weekdays
 * @var array<string, string> $errors
 * @var array<string, string> $old date_from, date_to
 * @var array<string, bool> $can
 */
$err = static fn (string $key): string => isset($errors[$key]) ? '<br><span role="alert">' . e($errors[$key]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'services', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Service « ' . e($service['name']) . ' » 🕒',
    'icon' => '🕒',
    'content' => '',
], null) ?>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<ul>
    <li>Ligne : <a href="/lignes/<?= e($route['id']) ?>"><?= e($route['code']) ?> — <?= e($route['name']) ?></a> (<?= e($route['status']) ?>)</li>
    <li>Heure de départ : <strong><?= e(substr((string) $service['departure_time'], 0, 5)) ?></strong> (heure locale)</li>
    <li>Jours : <?= e(implode(', ', array_map(static fn (int $d): string => $weekdays[$d] ?? (string) $d, $service['days']))) ?></li>
    <li>Validité : du <?= e($service['valid_from']) ?><?= $service['valid_to'] !== null ? ' au ' . e($service['valid_to']) : ' (sans fin)' ?></li>
    <li>État : <?= (int) $service['is_active'] === 1 ? 'Actif' : 'Inactif' ?></li>
</ul>

<p>
    <a href="/services">← Tous les services</a>
    <?php if ($can['edit']): ?>| <a href="/services/<?= e($service['id']) ?>/modifier">Modifier</a><?php endif; ?>
</p>

<?php if ($can['generate']): ?>
    <h2>Générer les départs</h2>
    <p>
        Crée un départ (non affecté) pour chaque jour de circulation de la période choisie, dans les limites de la validité du service
        (92 jours maximum à la fois). Les jours qui ont déjà un départ de ce service sont ignorés : on peut relancer sans doublon.
        La ligne doit être active.
    </p>
    <form method="post" action="/services/<?= e($service['id']) ?>/generer">
        <?= csrf_field() ?>
        <p>
            <label>Du *
                <input type="date" name="date_from" required value="<?= e($old['date_from'] ?? '') ?>">
            </label><?= $err('date_from') ?>
        </p>
        <p>
            <label>Au *
                <input type="date" name="date_to" required value="<?= e($old['date_to'] ?? '') ?>">
            </label><?= $err('date_to') ?>
        </p>
        <button type="submit">Générer les départs</button>
    </form>
<?php endif; ?>
