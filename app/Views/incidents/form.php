<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $drivers vide en mode « chauffeur » (own) ou en modification
 * @var list<array<string, mixed>> $departures
 * @var array<string, mixed>|null $own chauffeur imposé (droit incidents.report)
 * @var array<string, string> $typeLabels
 * @var array<string, string> $severityLabels
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => $old[$k] ?? '';
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'incidents', 'user' => $user], null) ?>

<h1><?= $mode === 'create' ? 'Déclarer un incident' : 'Modifier l\'incident' ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<form method="post" action="<?= $mode === 'create' ? '/incidents' : '/incidents/' . e((int) $id) ?>">
    <?= csrf_field() ?>
    <?php if ($mode === 'edit'): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>

    <p><label>Type *
        <select name="type" required>
            <?php foreach ($typeLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $val('type') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label><?= $err('type') ?></p>
    <p><label>Gravité *
        <select name="severity" required>
            <?php foreach ($severityLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $val('severity') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label><?= $err('severity') ?></p>
    <p><label>Date et heure (heure locale) *
        <input type="datetime-local" name="occurred_at" required value="<?= e($val('occurred_at')) ?>"></label><?= $err('occurred_at') ?></p>
    <p><label>Description *
        <textarea name="description" required minlength="3" maxlength="5000" rows="5" cols="60"><?= e($val('description')) ?></textarea></label><?= $err('description') ?></p>

    <?php if ($mode === 'create'): ?>
        <p>
            <label>Bus<?= $own !== null ? ' (facultatif)' : '' ?>
                <select name="bus_id">
                    <option value="">— Aucun —</option>
                    <?php foreach ($buses as $b): ?>
                        <option value="<?= e($b['id']) ?>"<?= $val('bus_id') === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('bus_id') ?>
        </p>
        <?php if ($own !== null): ?>
            <p>Chauffeur concerné : <strong><?= e(trim((string) ($own['last_name'] ?? '') . ' ' . (string) ($own['first_name'] ?? ''))) ?></strong> (votre compte)</p>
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
            <p>
                <label>Départ concerné
                    <select name="departure_id">
                        <option value="">— Aucun —</option>
                        <?php foreach ($departures as $d): ?>
                            <option value="<?= e($d['id']) ?>"<?= $val('departure_id') === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label><?= $err('departure_id') ?>
            </p>
        <?php endif; ?>
        <p><em>Rattachez l'incident à un départ, un bus ou un chauffeur (au moins un).</em></p>
    <?php endif; ?>

    <button type="submit"><?= $mode === 'create' ? 'Déclarer l\'incident' : 'Enregistrer' ?></button>
    <a href="<?= $mode === 'create' ? '/incidents' : '/incidents/' . e((int) $id) ?>">Annuler</a>
</form>
