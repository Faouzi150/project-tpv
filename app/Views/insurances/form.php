<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $buses
 * @var string $busLabel plaque du bus (modification)
 * @var array<string, string> $statusLabels
 * @var list<array<string, mixed>> $documents
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => $old[$k] ?? '';
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'insurances', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Nouvelle assurance' : 'Modifier la police' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<form method="post" action="<?= $mode === 'create' ? '/assurances' : '/assurances/' . e((int) $id) ?>">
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
        <p>Bus : <strong><?= e($busLabel) ?></strong> (non modifiable : créez une nouvelle police pour un autre bus)</p>
    <?php endif; ?>
    <p><label>Assureur *
        <input type="text" name="insurer" required maxlength="120" value="<?= e($val('insurer')) ?>"></label><?= $err('insurer') ?></p>
    <p><label>Numéro de police *
        <input type="text" name="policy_number" required maxlength="60" value="<?= e($val('policy_number')) ?>"></label><?= $err('policy_number') ?></p>
    <p><label>Début de la couverture *
        <input type="date" name="starts_on" required value="<?= e($val('starts_on')) ?>"></label><?= $err('starts_on') ?></p>
    <p><label>Échéance *
        <input type="date" name="expires_on" required value="<?= e($val('expires_on')) ?>"></label><?= $err('expires_on') ?></p>
    <p><label>Prime (DZD)
        <input type="number" name="premium_amount" min="0" step="0.01" value="<?= e($val('premium_amount')) ?>"></label><?= $err('premium_amount') ?></p>
    <?php if ($mode === 'edit'): ?>
        <p><label>Statut *
            <select name="status" required>
                <?php foreach ($statusLabels as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $val('status') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label><?= $err('status') ?></p>
    <?php endif; ?>

    <button type="submit"><?= $mode === 'create' ? 'Enregistrer la police' : 'Enregistrer' ?></button>
    <a href="/assurances">Annuler</a>
</form>

<?php if ($mode === 'edit'): ?>
    <hr>
    <h2>Documents</h2>
    <?php if ($documents === []): ?><p><em>Aucun document rattaché.</em></p><?php else: ?>
        <ul><?php foreach ($documents as $d): ?>
            <li><a href="/documents/<?= e($d['id']) ?>"><?= e($d['original_name']) ?></a></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($can['upload']): ?><p><a href="/documents/nouveau?target_type=policy&amp;target_id=<?= e((int) $id) ?>">+ Joindre un document</a></p><?php endif; ?>

    <?php if ($can['delete']): ?>
        <hr>
        <h2>Supprimer cette police</h2>
        <form method="post" action="/assurances/<?= e((int) $id) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="_method" value="DELETE">
            <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cette police</label>
            <button type="submit">Supprimer</button>
        </form>
    <?php endif; ?>
<?php endif; ?>
