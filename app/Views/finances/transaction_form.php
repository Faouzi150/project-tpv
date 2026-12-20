<?php
/**
 * Formulaire de transaction manuelle (création / modification).
 * Le type (recette/dépense) est imposé par la catégorie choisie : il n'est pas saisissable.
 *
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $paymentMethods
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $routes
 * @var list<array<string, mixed>> $departures
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => (string) ($old[$k] ?? '');
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'finances', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Nouvelle transaction' : 'Modifier la transaction' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<p>Le montant est toujours positif, en DZD : le sens (recette ou dépense) vient de la catégorie.</p>

<form method="post" action="<?= $mode === 'create' ? '/finances/transactions' : '/finances/transactions/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <p>
        <label>Catégorie *
            <select name="category_id" required>
                <option value="">— Choisir —</option>
                <?php foreach (['income' => 'Recettes', 'expense' => 'Dépenses'] as $t => $label): ?>
                    <optgroup label="<?= e($label) ?>">
                    <?php foreach ($categories as $c): if ($c['type'] !== $t) continue; ?>
                        <option value="<?= e($c['id']) ?>"<?= $val('category_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </label><?= $err('category_id') ?>
    </p>
    <p><label>Montant (DZD) *
        <input type="number" name="amount" required min="0.01" step="0.01" inputmode="decimal" value="<?= e($val('amount')) ?>"></label><?= $err('amount') ?></p>
    <p><label>Date de la transaction *
        <input type="date" name="transaction_date" required value="<?= e($val('transaction_date')) ?>"></label><?= $err('transaction_date') ?></p>
    <p>
        <label>Moyen de paiement *
            <select name="payment_method_id" required>
                <option value="">— Choisir —</option>
                <?php foreach ($paymentMethods as $pm): ?>
                    <option value="<?= e($pm['id']) ?>"<?= $val('payment_method_id') === (string) $pm['id'] ? ' selected' : '' ?>><?= e($pm['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('payment_method_id') ?>
    </p>
    <p>
        <label>Bus (optionnel)
            <select name="bus_id">
                <option value="">— Aucun —</option>
                <?php foreach ($buses as $b): ?>
                    <option value="<?= e($b['id']) ?>"<?= $val('bus_id') === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?><?= !empty($b['fleet_number']) ? ' (' . e($b['fleet_number']) . ')' : '' ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('bus_id') ?>
    </p>
    <p>
        <label>Ligne (optionnel)
            <select name="route_id">
                <option value="">— Aucune —</option>
                <?php foreach ($routes as $r): ?>
                    <option value="<?= e($r['id']) ?>"<?= $val('route_id') === (string) $r['id'] ? ' selected' : '' ?>><?= e($r['code']) ?> — <?= e($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('route_id') ?>
    </p>
    <p>
        <label>Départ (optionnel)
            <select name="departure_id">
                <option value="">— Aucun —</option>
                <?php foreach ($departures as $d): ?>
                    <option value="<?= e($d['id']) ?>"<?= $val('departure_id') === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['service_date'] ?? '') ?> — <?= e($d['route_code'] ?? $d['route_id'] ?? '') ?><?= !empty($d['plate_number']) ? ' (' . e($d['plate_number']) . ')' : '' ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('departure_id') ?>
    </p>
    <p><label>Description
        <input type="text" name="description" maxlength="500" value="<?= e($val('description')) ?>"></label><?= $err('description') ?></p>
    <p><label>Référence
        <input type="text" name="reference" maxlength="100" value="<?= e($val('reference')) ?>"></label><?= $err('reference') ?></p>

    <button type="submit"><?= $mode === 'create' ? 'Enregistrer la transaction' : 'Enregistrer' ?></button>
    <?php if ($can['view']): ?><a href="/finances/transactions">Annuler</a><?php else: ?><a href="/finances">Annuler</a><?php endif; ?>
</form>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer cette transaction</h2>
    <form method="post" action="/finances/transactions/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cette transaction</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
