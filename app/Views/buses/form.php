<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 * @var array<string, string> $fuelLabels
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$err = static fn (string $key): string => isset($errors[$key])
    ? '<br><span role="alert">' . e($errors[$key]) . '</span>'
    : '';
$action = $mode === 'create' ? '/bus' : '/bus/' . (int) $id;
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'bus', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Nouveau bus' : 'Modifier le bus' ?></h1>

<form method="post" action="<?= e($action) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?>
        <input type="hidden" name="_method" value="PUT">
    <?php endif; ?>

    <p>
        <label>Plaque d'immatriculation *
            <input type="text" name="plate_number" required maxlength="20" value="<?= e($val('plate_number')) ?>">
        </label><?= $err('plate_number') ?>
    </p>
    <p>
        <label>Numéro de flotte
            <input type="text" name="fleet_number" maxlength="30" value="<?= e($val('fleet_number')) ?>">
        </label><?= $err('fleet_number') ?>
    </p>
    <p>
        <label>Marque
            <input type="text" name="brand" maxlength="60" value="<?= e($val('brand')) ?>">
        </label><?= $err('brand') ?>
    </p>
    <p>
        <label>Modèle
            <input type="text" name="model" maxlength="60" value="<?= e($val('model')) ?>">
        </label><?= $err('model') ?>
    </p>
    <p>
        <label>Année de fabrication
            <input type="number" name="manufacture_year" min="1950" max="2100" value="<?= e($val('manufacture_year')) ?>">
        </label><?= $err('manufacture_year') ?>
    </p>
    <p>
        <label>Nombre de places *
            <input type="number" name="seats" required min="1" max="200" value="<?= e($val('seats')) ?>">
        </label><?= $err('seats') ?>
    </p>
    <p>
        <label>Carburant *
            <select name="fuel_type" required>
                <?php foreach ($fuelLabels as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $val('fuel_type') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('fuel_type') ?>
    </p>
    <p>
        <label>Kilométrage (km)
            <input type="number" name="mileage_km" min="0" max="9999999" value="<?= e($val('mileage_km')) ?>">
        </label><?= $err('mileage_km') ?>
    </p>
    <p>
        <label>Statut *
            <select name="status" required>
                <?php foreach ($statusLabels as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $val('status') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('status') ?>
    </p>

    <button type="submit"><?= $mode === 'create' ? 'Ajouter le bus' : 'Enregistrer' ?></button>
    <a href="/bus">Annuler</a>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer ce bus</h2>
    <p>Le bus sera retiré de la liste et ne comptera plus dans le plafond de votre formule.</p>
    <form method="post" action="/bus/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce bus</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
