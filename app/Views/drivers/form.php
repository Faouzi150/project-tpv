<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$err = static fn (string $key): string => isset($errors[$key])
    ? '<br><span role="alert">' . e($errors[$key]) . '</span>'
    : '';
$action = $mode === 'create' ? '/chauffeurs' : '/chauffeurs/' . (int) $id;
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'drivers', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Nouveau chauffeur' : 'Modifier le chauffeur' ?></h1>

<form method="post" action="<?= e($action) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?>
        <input type="hidden" name="_method" value="PUT">
    <?php endif; ?>

    <p>
        <label>Prénom *
            <input type="text" name="first_name" required maxlength="80" value="<?= e($val('first_name')) ?>">
        </label><?= $err('first_name') ?>
    </p>
    <p>
        <label>Nom *
            <input type="text" name="last_name" required maxlength="80" value="<?= e($val('last_name')) ?>">
        </label><?= $err('last_name') ?>
    </p>
    <p>
        <label>Téléphone
            <input type="tel" name="phone" maxlength="30" value="<?= e($val('phone')) ?>">
        </label><?= $err('phone') ?>
    </p>
    <p>
        <label>Numéro de permis *
            <input type="text" name="license_number" required maxlength="40" value="<?= e($val('license_number')) ?>">
        </label><?= $err('license_number') ?>
    </p>
    <p>
        <label>Catégorie du permis
            <input type="text" name="license_category" maxlength="10" value="<?= e($val('license_category')) ?>">
        </label><?= $err('license_category') ?>
    </p>
    <p>
        <label>Expiration du permis *
            <input type="date" name="license_expires_on" required value="<?= e($val('license_expires_on')) ?>">
        </label><?= $err('license_expires_on') ?>
    </p>
    <p>
        <label>Date d'embauche
            <input type="date" name="hired_on" value="<?= e($val('hired_on')) ?>">
        </label><?= $err('hired_on') ?>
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

    <button type="submit"><?= $mode === 'create' ? 'Ajouter le chauffeur' : 'Enregistrer' ?></button>
    <a href="/chauffeurs">Annuler</a>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer ce chauffeur</h2>
    <p>Le chauffeur sera retiré de la liste et ne comptera plus dans le plafond de votre formule.</p>
    <form method="post" action="/chauffeurs/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce chauffeur</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
