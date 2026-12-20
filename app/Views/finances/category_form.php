<?php
/**
 * Modification d'une catégorie libre. Le changement de type est refusé par le repository
 * dès que des transactions utilisent la catégorie.
 *
 * @var App\Core\AuthUser $user
 * @var int $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => (string) ($old[$k] ?? '');
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'finances', 'user' => $user], null) ?>

<h1>Modifier la catégorie</h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<form method="post" action="/finances/categories/<?= e((int) $id) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="_method" value="PUT">

    <p><label>Nom *
        <input type="text" name="name" required maxlength="100" value="<?= e($val('name')) ?>"></label><?= $err('name') ?></p>
    <p>
        <label>Type *
            <select name="type" required>
                <option value="expense"<?= $val('type') === 'expense' ? ' selected' : '' ?>>Dépense</option>
                <option value="income"<?= $val('type') === 'income' ? ' selected' : '' ?>>Recette</option>
            </select>
        </label><?= $err('type') ?>
    </p>

    <button type="submit">Enregistrer</button>
    <a href="/finances/categories">Annuler</a>
</form>

<?php if ($can['delete']): ?>
    <hr>
    <h2>Supprimer cette catégorie</h2>
    <form method="post" action="/finances/categories/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cette catégorie</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
