<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array{used: int, limit: int|null} $quota
 * @var string|null $plan
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 * @var array<string, string> $fuelLabels
 */
$pageUrl = static fn (array $filters, int $page): string => '/bus?' . http_build_query(
    array_filter(['q' => $filters['q'], 'status' => $filters['status'], 'page' => $page], static fn ($v) => $v !== '')
);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'bus', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Mes bus 🚌',
    'icon' => '🚌',
    'content' =>
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Bus utilisés',
        'value' => $quota['used'] . ' / ' . ($quota['limit'] === null ? 'illimité' : $quota['limit']),
        'icon' => '🚌',
        'subtext' => $plan !== null ? 'Formule : ' . e($plan) : null,
    ]) .
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Ajouter un bus',
        'href' => '/bus/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : '') .
    '<form method="get" action="/bus" class="ds-form ds-mt-1">' .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'q',
        'type' => 'search',
        'label' => 'Recherche',
        'icon' => '🔍',
        'placeholder' => 'Plaque, n° de flotte, marque, modèle',
        'value' => $filters['q'],
    ]) . ' ' .
    \App\Core\View::render('partials/ds-input', [
        'name' => 'status',
        'type' => 'text',
        'label' => 'Statut',
        'icon' => '📋',
        'value' => $filters['status'],
    ]) . ' ' .
    '<button type="submit" class="ds-btn ds-btn-primary">Filtrer</button>' .
    ($filters['q'] !== '' || $filters['status'] !== '' ? ' <a href="/bus" class="ds-btn ds-btn-secondary">Réinitialiser</a>' : '') .
    '</form>' .
    ($result['items'] === [] ?
    \App\Core\View::render('partials/empty-state', [
        'icon' => '🚌',
        'title' => 'Aucun bus enregistré',
        'subtitle' => ($filters['q'] !== '' || $filters['status'] !== '') ? 'Aucun bus ne correspond à ces critères.' : 'Vous n\'avez pas encore ajouté de bus à votre parc.',
        'action' => $can['create'] ? [
            'label' => '+ Ajouter mon premier bus',
            'href' => '/bus/nouveau',
            'variant' => 'primary',
            'icon' => '➕',
        ] : null,
    ]) :
    '<p>' . e($result['total']) . ' bus.</p>' .
    '<div class="ds-table-wrap"><table class="ds-table">' .
    '<thead><tr>' .
    '<th>Plaque</th><th>N° de flotte</th><th>Marque / modèle</th><th>Année</th><th>Places</th><th>Carburant</th><th>Kilométrage</th><th>Statut</th>' .
    ($can['edit'] ? '<th>Actions</th>' : '') .
    '</tr></thead><tbody>' .
    implode('', array_map(function ($bus) use ($can, $statusLabels, $fuelLabels) {
        $actions = $can['edit'] ? '<td><a href="/bus/' . e($bus['id']) . '/modifier" class="ds-btn ds-btn-sm ds-btn-primary">Modifier 🚌</a></td>' : '';
        return '<tr>' .
            '<td><strong>' . e($bus['plate_number']) . '</strong></td>' .
            '<td>' . e($bus['fleet_number']) . '</td>' .
            '<td>' . e(trim((string) $bus['brand'] . ' ' . (string) $bus['model'])) . '</td>' .
            '<td>' . e($bus['manufacture_year']) . '</td>' .
            '<td>' . e($bus['seats']) . '</td>' .
            '<td>' . e($fuelLabels[$bus['fuel_type']] ?? $bus['fuel_type']) . '</td>' .
            '<td>' . e(number_format((int) $bus['mileage_km'], 0, ',', ' ')) . ' km</td>' .
            '<td><span class="ds-badge ds-badge-' . ($bus['status'] === 'actif' ? 'success' : 'neutral') . '">' . e($statusLabels[$bus['status']] ?? $bus['status']) . '</span></td>' .
            $actions .
            '</tr>';
    }, $result['items'])) .
    '</tbody></table></div>' .
    ($result['pages'] > 1 ?
    '<nav aria-label="Pagination" class="ds-mt-1"><p>' .
    'Page ' . e($result['page']) . ' sur ' . e($result['pages']) .
    ($result['page'] > 1 ? ' | <a href="' . e($pageUrl($filters, $result['page'] - 1)) . '">Précédent</a>' : '') .
    ($result['page'] < $result['pages'] ? ' | <a href="' . e($pageUrl($filters, $result['page'] + 1)) . '">Suivant</a>' : '') .
    '</p></nav>' : ''))
],
    null) ?>
