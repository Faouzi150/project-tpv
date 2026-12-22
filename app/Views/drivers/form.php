<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$err = static fn (string $key): string => isset($errors[$key])
    ? '<br><span role="alert">' . e($errors[$key]) . '</span>'
    : '';
$action = $mode === 'create' ? '/chauffeurs' : '/chauffeurs/' . (int) $id;
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'drivers', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => $mode === 'create' ? 'Nouveau chauffeur 👤' : 'Modifier le chauffeur 👤',
    'icon' => '👤',
    'content' =>
    '<form method="post" action="' . e($action) . '" class="ds-form">' .
    csrf_field() .
    ($mode === 'edit' ? '<input type="hidden" name="_method" value="PUT">' : '') .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'first_name',
        'type' => 'text',
        'label' => 'Prénom *',
        'icon' => '👤',
        'placeholder' => 'Prénom',
        'value' => $val('first_name'),
        'required' => true,
        'errors' => $errors,
        'attrs' => ['maxlength' => '80'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'last_name',
        'type' => 'text',
        'label' => 'Nom *',
        'icon' => '👤',
        'placeholder' => 'Nom',
        'value' => $val('last_name'),
        'required' => true,
        'errors' => $errors,
        'attrs' => ['maxlength' => '80'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'phone',
        'type' => 'tel',
        'label' => 'Téléphone',
        'icon' => '📞',
        'placeholder' => '+213 00 00 00 00',
        'value' => $val('phone'),
        'errors' => $errors,
        'attrs' => ['maxlength' => '30'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'license_number',
        'type' => 'text',
        'label' => 'Numéro de permis *',
        'icon' => '🪪',
        'placeholder' => 'Numéro de permis',
        'value' => $val('license_number'),
        'required' => true,
        'errors' => $errors,
        'attrs' => ['maxlength' => '40'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'license_category',
        'type' => 'text',
        'label' => 'Catégorie du permis',
        'icon' => '🪪',
        'placeholder' => 'Cat. B, C, D...',
        'value' => $val('license_category'),
        'errors' => $errors,
        'attrs' => ['maxlength' => '10'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'license_expires_on',
        'type' => 'date',
        'label' => 'Expiration du permis *',
        'icon' => '📅',
        'value' => $val('license_expires_on'),
        'required' => true,
        'errors' => $errors,
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'hired_on',
        'type' => 'date',
        'label' => 'Date d\'embauche',
        'icon' => '📅',
        'value' => $val('hired_on'),
        'errors' => $errors,
    ]) .
    // Select pour statut
    '' .
    '<button type="submit" class="ds-btn ds-btn-primary">' . ($mode === 'create' ? 'Ajouter le chauffeur' : 'Enregistrer') . '</button>' .
    ' <a href="/chauffeurs" class="ds-btn ds-btn-secondary">Annuler</a>' .
    '</form>' .
    ($mode === 'edit' && $can['delete'] ?
    '<hr>' .
    '<h3 class="ds-mt-2">Supprimer ce chauffeur 🗑️</h3>' .
    '<p>Le chauffeur sera retiré de la liste et ne comptera plus dans le plafond de votre formule.</p>' .
    '<form method="post" action="/chauffeurs/' . (int) $id . '" class="ds-form">' .
    csrf_field() .
    '<input type="hidden" name="_method" value="DELETE">' .
    '<label class="ds-flex-label">' .
    '<input type="checkbox" name="confirm" value="1" required>' .
    'Je confirme la suppression de ce chauffeur' .
    '</label>' .
    '<button type="submit" class="ds-btn ds-btn-danger">Supprimer</button>' .
    '</form>' :
    ''),
], null) ?>

<?php if ($mode === 'edit' && $can['delete']): ?>
    <hr>
    <h2>Supprimer ce chauffeur</h2>
    <p>Le chauffeur sera retiré de la liste et ne comptera plus dans le plafond de votre formule.</p>
    <form method="post" action="/chauffeurs/<?= e((int) $id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce chauffeur</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
