<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, bool> $can
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$err = static fn (string $key): string => isset($errors[$key]) ? '<br><span role="alert">' . e($errors[$key]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'stops', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Nouvel arrêt' : 'Modifier l\'arrêt' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<form method="post" action="<?= $mode === 'create' ? '/arrets' : '/arrets/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <p>
        <label>Nom de l'arrêt *
            <input type="text" name="name" required maxlength="120" value="<?= e($val('name')) ?>">
        </label><?= $err('name') ?>
    </p>
    <p>
        <label>Ville *
            <input type="text" name="city" required maxlength="80" value="<?= e($val('city')) ?>">
        </label><?= $err('city') ?>
    </p>
    <p>
        <label>Adresse
            <input type="text" name="address" maxlength="255" value="<?= e($val('address')) ?>">
        </label><?= $err('address') ?>
    </p>
    <p>
        <label>Latitude
            <input type="text" name="latitude" inputmode="decimal" placeholder="36.191113" value="<?= e($val('latitude')) ?>">
        </label><?= $err('latitude') ?>
    </p>
    <p>
        <label>Longitude
            <input type="text" name="longitude" inputmode="decimal" placeholder="5.413728" value="<?= e($val('longitude')) ?>">
        </label><?= $err('longitude') ?>
    </p>

    <button type="submit"><?= $mode === 'create' ? 'Ajouter l\'arrêt' : 'Enregistrer' ?></button>
    <a href="/arrets">Annuler</a>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer cet arrêt</h2>
    <p>Un arrêt desservi par une ligne ne peut pas être supprimé : retirez-le d'abord de l'itinéraire de ces lignes.</p>
    <form method="post" action="/arrets/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cet arrêt</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
