<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $can
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$err = static fn (string $key): string => isset($errors[$key]) ? '<br><span role="alert">' . e($errors[$key]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'routes', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => $mode === 'create' ? 'Nouvelle ligne 🛣️' : 'Modifier la ligne 🛣️',
    'icon' => '🛣️',
    'content' => '',
], null) ?>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<?php if ($mode === 'create'): ?>
    <p>La ligne est créée en brouillon. Vous ajouterez ensuite ses arrêts ; elle ne pourra être activée qu'avec au moins 2 arrêts.</p>
<?php endif; ?>

<form method="post" action="<?= $mode === 'create' ? '/lignes' : '/lignes/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <p>
        <label>Code *
            <input type="text" name="code" required maxlength="30" value="<?= e($val('code')) ?>">
        </label><?= $err('code') ?>
    </p>
    <p>
        <label>Nom *
            <input type="text" name="name" required maxlength="150" value="<?= e($val('name')) ?>">
        </label><?= $err('name') ?>
    </p>
    <p>
        <label>Distance totale (km) *
            <input type="number" name="distance_km" required min="0.01" max="999999.99" step="0.01" value="<?= e($val('distance_km')) ?>">
        </label><?= $err('distance_km') ?>
    </p>
    <p>
        <label>Durée totale (minutes) *
            <input type="number" name="duration_min" required min="1" max="65535" step="1" value="<?= e($val('duration_min')) ?>">
        </label><?= $err('duration_min') ?>
    </p>
    <?php if ($mode === 'edit'): ?>
        <p>
            <label>Statut *
                <select name="status" required>
                    <?php foreach ($statusLabels as $code => $label): ?>
                        <option value="<?= e($code) ?>"<?= $val('status') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('status') ?>
        </p>
    <?php endif; ?>

    <button type="submit"><?= $mode === 'create' ? 'Créer la ligne' : 'Enregistrer' ?></button>
    <a href="<?= $mode === 'create' ? '/lignes' : '/lignes/' . e((int) $id) ?>">Annuler</a>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer cette ligne</h2>
    <p>Impossible tant que la ligne a des services ou des départs planifiés, affectés ou en cours. Supprimer un service ne supprime pas les départs déjà générés.</p>
    <p><a href="/departs?route_id=<?= e((int) $id) ?>&amp;date_from=">Voir tous les départs de cette ligne (toutes dates)</a></p>
    <form method="post" action="/lignes/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cette ligne</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
