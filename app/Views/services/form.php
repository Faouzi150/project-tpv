<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<int> $days jours cochés
 * @var array<int, string> $weekdays
 * @var list<array<string, mixed>> $routes
 * @var array<string, mixed>|null $route ligne du service (modification : non modifiable)
 * @var array<string, bool> $can
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$err = static fn (string $key): string => isset($errors[$key]) ? '<br><span role="alert">' . e($errors[$key]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'services', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => $mode === 'create' ? 'Nouveau service 🕒' : 'Modifier le service 🕒',
    'icon' => '🕒',
    'content' => '',
], null) ?>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<form method="post" action="<?= $mode === 'create' ? '/services' : '/services/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <?php if ($mode === 'create'): ?>
        <p>
            <label>Ligne *
                <select name="route_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($routes as $r): ?>
                        <option value="<?= e($r['id']) ?>"<?= $val('route_id') === (string) $r['id'] ? ' selected' : '' ?>><?= e($r['code']) ?> — <?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('route_id') ?>
        </p>
    <?php elseif ($route !== null): ?>
        <p>Ligne : <strong><?= e($route['code']) ?> — <?= e($route['name']) ?></strong> (non modifiable : créez un autre service pour une autre ligne)</p>
    <?php endif; ?>

    <p>
        <label>Nom du service *
            <input type="text" name="name" required maxlength="120" value="<?= e($val('name')) ?>">
        </label><?= $err('name') ?>
    </p>
    <p>
        <label>Heure de départ (heure locale) *
            <input type="time" name="departure_time" required value="<?= e($val('departure_time')) ?>">
        </label><?= $err('departure_time') ?>
    </p>
    <fieldset>
        <legend>Jours de circulation *</legend>
        <?php foreach ($weekdays as $n => $label): ?>
            <label><input type="checkbox" name="days[]" value="<?= e($n) ?>"<?= in_array($n, $days, true) ? ' checked' : '' ?>> <?= e($label) ?></label>
        <?php endforeach; ?>
        <?= $err('days') ?>
    </fieldset>
    <p>
        <label>Valable à partir du *
            <input type="date" name="valid_from" required value="<?= e($val('valid_from')) ?>">
        </label><?= $err('valid_from') ?>
    </p>
    <p>
        <label>Jusqu'au (facultatif)
            <input type="date" name="valid_to" value="<?= e($val('valid_to')) ?>">
        </label><?= $err('valid_to') ?>
    </p>
    <p>
        <label><input type="checkbox" name="is_active" value="1"<?= $val('is_active') === '1' ? ' checked' : '' ?>> Service actif</label>
    </p>

    <button type="submit"><?= $mode === 'create' ? 'Créer le service' : 'Enregistrer' ?></button>
    <a href="<?= $mode === 'create' ? '/services' : '/services/' . e((int) $id) ?>">Annuler</a>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer ce service</h2>
    <p>Les départs déjà générés restent planifiés ; supprimez-les ou annulez-les séparément si nécessaire.</p>
    <form method="post" action="/services/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce service</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
