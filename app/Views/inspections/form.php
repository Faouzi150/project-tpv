<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $buses
 * @var string $busLabel
 * @var array<string, string> $resultLabels
 * @var list<array<string, mixed>> $documents
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => $old[$k] ?? '';
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'inspections', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Nouveau contrôle technique' : 'Modifier le contrôle technique' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<form method="post" action="<?= $mode === 'create' ? '/controles-techniques' : '/controles-techniques/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <?php if ($mode === 'create'): ?>
        <p>
            <label>Bus *
                <select name="bus_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($buses as $b): ?>
                        <option value="<?= e($b['id']) ?>"<?= $val('bus_id') === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('bus_id') ?>
        </p>
    <?php else: ?>
        <p>Bus : <strong><?= e($busLabel) ?></strong> (non modifiable)</p>
    <?php endif; ?>
    <p><label>Date du contrôle *
        <input type="date" name="inspected_on" required value="<?= e($val('inspected_on')) ?>"></label><?= $err('inspected_on') ?></p>
    <p><label>Prochaine échéance *
        <input type="date" name="next_due_on" required value="<?= e($val('next_due_on')) ?>"></label><?= $err('next_due_on') ?></p>
    <p><label>Résultat *
        <select name="result" required>
            <?php foreach ($resultLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $val('result') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label><?= $err('result') ?></p>
    <p><label>Centre de contrôle
        <input type="text" name="center" maxlength="150" value="<?= e($val('center')) ?>"></label><?= $err('center') ?></p>
    <p><label>Coût (DZD)
        <input type="number" name="cost" min="0" step="0.01" value="<?= e($val('cost')) ?>"></label><?= $err('cost') ?></p>

    <button type="submit"><?= $mode === 'create' ? 'Enregistrer le contrôle' : 'Enregistrer' ?></button>
    <a href="/controles-techniques">Annuler</a>
</form>

<?php if ($mode === 'edit'): ?>
    <hr>
    <h2>Documents</h2>
    <?php if ($documents === []): ?><p><em>Aucun document rattaché.</em></p><?php else: ?>
        <ul><?php foreach ($documents as $d): ?>
            <li><a href="/documents/<?= e($d['id']) ?>"><?= e($d['original_name']) ?></a></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($can['upload']): ?><p><a href="/documents/nouveau?target_type=inspection&amp;target_id=<?= e((int) $id) ?>">+ Joindre un document</a></p><?php endif; ?>

    <?php if ($can['delete']): ?>
        <hr>
        <h2>Supprimer ce contrôle</h2>
        <form method="post" action="/controles-techniques/<?= e((int) $id) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="_method" value="DELETE">
            <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce contrôle</label>
            <button type="submit">Supprimer</button>
        </form>
    <?php endif; ?>
<?php endif; ?>
