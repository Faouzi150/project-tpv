<?php
/**
 * @var App\Core\AuthUser $user
 * @var string $mode 'create' ou 'edit'
 * @var int|null $id
 * @var array<string, string> $old
 * @var array<string, string> $errors
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 * @var array<string, string> $fuelLabels
 */
$val = static fn (string $key): string => $old[$key] ?? '';
$action = $mode === 'create' ? '/bus' : '/bus/' . (int) $id;
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'bus', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => $mode === 'create' ? 'Nouveau bus 🚌' : 'Modifier le bus 🚌',
    'icon' => '🚌',
    'content' =>
    '<form method="post" action="' . e($action) . '" class="ds-form">' .
    csrf_field() .
    ($mode === 'edit' ? '<input type="hidden" name="_method" value="PUT">' : '') .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'plate_number',
        'type' => 'text',
        'label' => 'Plaque d\'immatriculation *',
        'icon' => '🚗',
        'placeholder' => 'AB-123-CD',
        'value' => $val('plate_number'),
        'required' => true,
        'errors' => $errors,
        'attrs' => ['maxlength' => '20'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'fleet_number',
        'type' => 'text',
        'label' => 'Numéro de flotte',
        'icon' => '🔢',
        'placeholder' => 'N° de flotte',
        'value' => $val('fleet_number'),
        'errors' => $errors,
        'attrs' => ['maxlength' => '30'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'brand',
        'type' => 'text',
        'label' => 'Marque',
        'icon' => '�',
        'placeholder' => 'Marque',
        'value' => $val('brand'),
        'errors' => $errors,
        'attrs' => ['maxlength' => '60'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'model',
        'type' => 'text',
        'label' => 'Modèle',
        'icon' => '🚐',
        'placeholder' => 'Modèle',
        'value' => $val('model'),
        'errors' => $errors,
        'attrs' => ['maxlength' => '60'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'manufacture_year',
        'type' => 'number',
        'label' => 'Année de fabrication',
        'icon' => '📅',
        'value' => $val('manufacture_year'),
        'errors' => $errors,
        'attrs' => ['min' => '1950', 'max' => '2100'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'seats',
        'type' => 'number',
        'label' => 'Nombre de places *',
        'icon' => '💺',
        'value' => $val('seats'),
        'required' => true,
        'errors' => $errors,
        'attrs' => ['min' => '1', 'max' => '200'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'fuel_type',
        'type' => 'text',
        'label' => 'Carburant *',
        'icon' => '⛽',
        'value' => $val('fuel_type'),
        'required' => true,
        'errors' => $errors,
        'attrs' => [],
    ]) .
    // Select pour fuel_type (remplace ds-input ci-dessus car c'est un select)
    '' .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'mileage_km',
        'type' => 'number',
        'label' => 'Kilométrage (km)',
        'icon' => '📏',
        'value' => $val('mileage_km'),
        'errors' => $errors,
        'attrs' => ['min' => '0', 'max' => '9999999'],
    ]) .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'status',
        'type' => 'text',
        'label' => 'Statut *',
        'icon' => '📊',
        'value' => $val('status'),
        'required' => true,
        'errors' => $errors,
    ]) .
    '<button type="submit" class="ds-btn ds-btn-primary">' . ($mode === 'create' ? 'Ajouter le bus' : 'Enregistrer') . '</button>' .
    ' <a href="/bus" class="ds-btn ds-btn-secondary">Annuler</a>' .
    '</form>' .
    ($mode === 'edit' && $can['delete'] ?
    '<hr>' .
    '<h3 class="ds-mt-2">Supprimer ce bus 🗑️</h3>' .
    '<p>Le bus sera retiré de la liste et ne comptera plus dans le plafond de votre formule.</p>' .
    '<form method="post" action="/bus/' . (int) $id . '" class="ds-form">' .
    csrf_field() .
    '<input type="hidden" name="_method" value="DELETE">' .
    '<label class="ds-flex-label">' .
    '<input type="checkbox" name="confirm" value="1" required>' .
    'Je confirme la suppression de ce bus' .
    '</label>' .
    '<button type="submit" class="ds-btn ds-btn-danger">Supprimer</button>' .
    '</form>' :
    ''),
], null) ?>
