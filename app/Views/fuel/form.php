<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $drivers vide en mode « chauffeur » (own)
 * @var array<string, mixed>|null $own chauffeur imposé (droit fuel.create_own)
 * @var string $busLabel
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => $old[$k] ?? '';
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'fuel', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Enregistrer un plein' : 'Modifier le plein' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<p>Indiquez le prix au litre ou le montant total (l'autre est calculé). Le kilométrage met à jour le compteur du bus. Montants en DZD, date en heure locale.</p>

<form method="post" action="<?= $mode === 'create' ? '/carburant' : '/carburant/' . e((int) $id) ?>">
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

    <?php if ($own !== null): ?>
        <p>Chauffeur : <strong><?= e(trim((string) ($own['last_name'] ?? '') . ' ' . (string) ($own['first_name'] ?? ''))) ?></strong> (votre compte)</p>
    <?php else: ?>
        <p>
            <label>Chauffeur
                <select name="driver_id">
                    <option value="">— Aucun —</option>
                    <?php foreach ($drivers as $d): ?>
                        <option value="<?= e($d['id']) ?>"<?= $val('driver_id') === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['last_name']) ?> <?= e($d['first_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('driver_id') ?>
        </p>
    <?php endif; ?>

    <p><label>Date et heure du plein *
        <input type="datetime-local" name="filled_at" required value="<?= e($val('filled_at')) ?>"></label><?= $err('filled_at') ?></p>
    <p><label>Litres *
        <input type="number" name="liters" required min="0.01" step="0.01" inputmode="decimal" value="<?= e($val('liters')) ?>"></label><?= $err('liters') ?></p>
    <p><label>Prix au litre (DZD)
        <input type="number" name="unit_price" min="0" step="0.001" inputmode="decimal" value="<?= e($val('unit_price')) ?>"></label><?= $err('unit_price') ?></p>
    <p><label>Montant total (DZD)
        <input type="number" name="total_amount" min="0" step="0.01" inputmode="decimal" value="<?= e($val('total_amount')) ?>"></label><?= $err('total_amount') ?></p>
    <p><label>Kilométrage au compteur
        <input type="number" name="mileage_km" min="0" step="1" inputmode="numeric" value="<?= e($val('mileage_km')) ?>"></label><?= $err('mileage_km') ?></p>
    <p><label>Station
        <input type="text" name="station" maxlength="150" value="<?= e($val('station')) ?>"></label><?= $err('station') ?></p>

    <button type="submit"><?= $mode === 'create' ? 'Enregistrer le plein' : 'Enregistrer' ?></button>
    <?php if ($can['view']): ?><a href="/carburant">Annuler</a><?php else: ?><a href="/dashboard">Annuler</a><?php endif; ?>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer ce plein</h2>
    <form method="post" action="/carburant/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce plein</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
