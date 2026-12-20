<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, string> $old target_type, doc_type, bus_id, driver_id, other_id
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $drivers
 * @var array<string, string> $targetLabels
 * @var array<string, string> $docTypes
 * @var string $maxMb
 * @var array<string, bool> $can
 */
$val = static fn (string $k): string => $old[$k] ?? '';
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'documents', 'user' => $user], null) ?>

<h1>Envoyer un document</h1>

<p>Formats acceptés : PDF, JPEG, PNG, WebP — <?= e($maxMb) ?> Mo maximum. Le type du fichier est contrôlé sur son contenu, pas sur son nom.
   Les fichiers sont stockés hors du site public et ne sont accessibles qu'aux utilisateurs autorisés de votre entreprise.</p>

<form method="post" action="/documents" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <p><label>Fichier *
        <input type="file" name="file" required accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"></label><?= $err('file') ?></p>
    <p><label>Type de document *
        <select name="doc_type" required>
            <?php foreach ($docTypes as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $val('doc_type') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label><?= $err('doc_type') ?></p>

    <fieldset>
        <legend>Rattacher à *</legend>
        <p><label>Élément
            <select name="target_type" required>
                <?php foreach ($targetLabels as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $val('target_type') === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label><?= $err('target_type') ?></p>
        <p>Selon l'élément choisi, remplissez <strong>un seul</strong> des champs ci-dessous.</p>
        <p><label>Bus
            <select name="bus_id">
                <option value="">—</option>
                <?php foreach ($buses as $b): ?>
                    <option value="<?= e($b['id']) ?>"<?= $val('bus_id') === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?></option>
                <?php endforeach; ?>
            </select></label><?= $err('bus_id') ?></p>
        <p><label>Chauffeur
            <select name="driver_id">
                <option value="">—</option>
                <?php foreach ($drivers as $d): ?>
                    <option value="<?= e($d['id']) ?>"<?= $val('driver_id') === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['last_name']) ?> <?= e($d['first_name']) ?></option>
                <?php endforeach; ?>
            </select></label><?= $err('driver_id') ?></p>
        <p><label>N° de l'assurance, du contrôle technique, de la maintenance ou de l'incident
            <input type="number" name="other_id" min="1" step="1" value="<?= e($val('other_id')) ?>"></label><?= $err('other_id') ?></p>
    </fieldset>

    <button type="submit">Envoyer</button>
    <a href="/documents">Annuler</a>
</form>
