<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $routes lignes actives
 * @var string $today
 * @var array<string, bool> $can
 */
$val = static fn (string $key, string $default = ''): string => $old[$key] ?? $default;
$err = static fn (string $key): string => isset($errors[$key]) ? '<br><span role="alert">' . e($errors[$key]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'departures', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Nouveau départ ponctuel 🚌',
    'icon' => '🚌',
    'content' => '',
], null) ?>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<?php if ($routes === []): ?>
    <p>Aucune ligne active : <a href="/lignes">activez d'abord une ligne</a> (au moins 2 arrêts) pour créer des départs.</p>
<?php else: ?>
    <form method="post" action="/departs">
        <?= csrf_field() ?>
        <p>
            <label>Ligne *
                <select name="route_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($routes as $r): ?>
                        <option value="<?= e($r['id']) ?>"<?= $val('route_id') === (string) $r['id'] ? ' selected' : '' ?>><?= e($r['code']) ?> — <?= e($r['name']) ?> (<?= e($r['duration_min']) ?> min)</option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('route_id') ?>
        </p>
        <p>
            <label>Date *
                <input type="date" name="service_date" required value="<?= e($val('service_date', $today)) ?>">
            </label><?= $err('service_date') ?>
        </p>
        <p>
            <label>Heure de départ (heure locale) *
                <input type="time" name="departure_time" required value="<?= e($val('departure_time')) ?>">
            </label><?= $err('departure_time') ?>
        </p>
        <p>
            <label>Durée en minutes (facultatif : par défaut, celle de la ligne)
                <input type="number" name="duration_min" min="1" max="1440" step="1" value="<?= e($val('duration_min')) ?>">
            </label><?= $err('duration_min') ?>
        </p>
        <p>
            <label>Notes
                <textarea name="notes" maxlength="1000" rows="3" cols="50"><?= e($val('notes')) ?></textarea>
            </label><?= $err('notes') ?>
        </p>
        <button type="submit">Créer le départ</button>
        <a href="/departs">Annuler</a>
    </form>
<?php endif; ?>
