<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $buses
 * @var string $busLabel
 * @var array<string, string> $typeLabels
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => $old[$k] ?? '';
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'maintenance', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Programmer une maintenance' : 'Modifier la maintenance' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<p>Les dates sont en heure locale. Tant qu'une maintenance « bloque le bus », celui-ci ne peut être affecté à aucun départ sur la période,
   et il ne peut pas être immobilisé s'il est déjà engagé sur un départ. Une fin vide = immobilisation sans date de fin.</p>

<form method="post" action="<?= $mode === 'create' ? '/maintenances' : '/maintenances/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <?php if ($mode === 'create'): ?>
        <p>
            <label>Bus *
                <select name="bus_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($buses as $b): ?>
                        <option value="<?= e($b['id']) ?>"<?= $val('bus_id') === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?> (<?= e(number_format((int) $b['mileage_km'], 0, ',', ' ')) ?> km)</option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('bus_id') ?>
        </p>
    <?php else: ?>
        <p>Bus : <strong><?= e($busLabel) ?></strong> (non modifiable)</p>
    <?php endif; ?>
    <p><label>Type *
        <select name="maintenance_type" required>
            <?php foreach ($typeLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $val('maintenance_type') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label><?= $err('maintenance_type') ?></p>
    <?php if ($mode === 'create'): ?>
        <p><label>Situation *
            <select name="status" required>
                <option value="planned"<?= $val('status') === 'planned' ? ' selected' : '' ?>>Planifiée</option>
                <option value="in_progress"<?= $val('status') === 'in_progress' ? ' selected' : '' ?>>Déjà en cours</option>
                <option value="done"<?= $val('status') === 'done' ? ' selected' : '' ?>>Déjà terminée (historique)</option>
            </select></label><?= $err('status') ?></p>
    <?php endif; ?>
    <p><label>Début *
        <input type="datetime-local" name="starts_at" required value="<?= e($val('starts_at')) ?>"></label><?= $err('starts_at') ?></p>
    <p><label>Fin (facultatif)
        <input type="datetime-local" name="ends_at" value="<?= e($val('ends_at')) ?>"></label><?= $err('ends_at') ?></p>
    <p><label><input type="checkbox" name="blocks_bus" value="1"<?= $val('blocks_bus') === '1' ? ' checked' : '' ?>> Bloque le bus (indisponible pour les départs)</label></p>
    <p><label>Description
        <input type="text" name="description" maxlength="1000" size="60" value="<?= e($val('description')) ?>"></label><?= $err('description') ?></p>
    <p><label>Fournisseur / garage
        <input type="text" name="supplier" maxlength="150" value="<?= e($val('supplier')) ?>"></label><?= $err('supplier') ?></p>
    <p><label>Coût (DZD)
        <input type="number" name="cost" min="0" step="0.01" inputmode="decimal" value="<?= e($val('cost')) ?>"></label><?= $err('cost') ?></p>
    <p><label>Kilométrage du bus (obligatoire pour une préventive terminée)
        <input type="number" name="mileage_km" min="0" step="1" inputmode="numeric" value="<?= e($val('mileage_km')) ?>"></label><?= $err('mileage_km') ?></p>

    <button type="submit"><?= $mode === 'create' ? 'Enregistrer' : 'Enregistrer les modifications' ?></button>
    <a href="<?= $mode === 'create' ? '/maintenances' : '/maintenances/' . e((int) $id) ?>">Annuler</a>
</form>
