<?php
/**
 * @var App\Core\AuthUser $user
 * @var App\Core\Tenant $tenant
 * @var array<string, mixed> $usage résultat de SubscriptionRepository::usage()
 * @var array<string, int> $ops chiffres d'exploitation (selon les permissions)
 * @var array<string, mixed> $fleet alertes et chiffres du parc (selon les permissions)
 * @var array<string, mixed>|null $finances aperçu financier du mois en cours (null sans droit financier)
 */
$sub     = $usage['subscription'];
$quotaOf = static fn (array $q): string => $q['used'] . ' / ' . ($q['limit'] === null ? 'illimité' : (string) $q['limit']);
$alertLine = static fn (array $c): string => $c['total'] === 0
    ? 'aucune alerte'
    : '<span class="ds-badge ds-badge-danger">' . (int) $c['critical'] . ' critique(s)</span> '
    . '<span class="ds-badge ds-badge-warning">' . (int) $c['warning'] . ' à surveiller</span>'
    . ($c['info'] > 0 ? ' <span class="ds-badge ds-badge-info">' . (int) $c['info'] . ' info(s)</span>' : '');
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => null, 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Vue d\'ensemble de l\'entreprise 🏢',
    'icon' => '🏢',
    'subtitle' => 'Informations clés de votre entreprise et de votre abonnement.',
    'content' =>
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Formule',
        'value' => $sub === null ? 'Aucun abonnement' : e($sub['plan_name']),
        'icon' => '📋',
        'subtext' => $sub === null ? 'Aucun abonnement actif' : 'Statut : ' . e($sub['status']),
    ]) .
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Bus',
        'value' => $quotaOf($usage['buses']),
        'icon' => '🚌',
    ]) .
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Chauffeurs',
        'value' => $quotaOf($usage['drivers']),
        'icon' => '👤',
    ]) .
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Identifiant entreprise',
        'value' => (string) $tenant->id(),
        'icon' => '🆔',
    ]),
], null) ?>

<?php if ($fleet !== []): ?>
<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Parc : alertes et suivi 🚨',
    'icon' => '🚨',
    'content' =>
    '<ul class="ds-list-plain">' .
    (isset($fleet['maintenance']) ? '<li class="ds-list-item-sm"><strong>Vidange (tous les 5 000 km) :</strong> ' . $alertLine($fleet['maintenance']) . '</li>' : '') .
    (isset($fleet['compliance']) ? '<li class="ds-list-item-sm"><strong>Assurances, contrôles, permis :</strong> ' . $alertLine($fleet['compliance']) . '</li>' : '') .
    (isset($fleet['maintenance_open']) ? '<li class="ds-list-item-sm"><strong>Maintenances :</strong> ' . e($fleet['maintenance_open']['in_progress']) . ' en cours, ' . e($fleet['maintenance_open']['planned']) . ' planifiée(s)</li>' : '') .
    (isset($fleet['incidents']) ? '<li class="ds-list-item-sm"><strong>Incidents ouverts :</strong> ' . e($fleet['incidents']['total']) . ' (dont ' . e($fleet['incidents']['critical']) . ' critique(s), ' . e($fleet['incidents']['major']) . ' majeur(s)) — <a href="/incidents?active=1">Voir</a></li>' : '') .
    (isset($fleet['incidents_own']) ? '<li><strong>Vos incidents en cours :</strong> ' . e($fleet['incidents_own']) . ' — <a href="/incidents?active=1">Voir</a></li>' : '') .
    '</ul>' .
    (isset($fleet['maintenance']) || isset($fleet['compliance']) ? '<p><a href="/alertes">Voir toutes les alertes du parc ⚠️</a></p>' : ''),
], null) ?>
<?php endif; ?>

<?php if ($ops !== []): ?>
<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Exploitation 🚌',
    'icon' => '🚌',
    'content' =>
    '<ul class="ds-list-plain">' .
    (isset($ops['stops']) ? '<li class="ds-list-item-sm"><strong>Arrêts :</strong> ' . e($ops['stops']) . ' — lignes actives : ' . e($ops['routes']) . '</li>' : '') .
    (isset($ops['services']) ? '<li class="ds-list-item-sm"><strong>Services actifs :</strong> ' . e($ops['services']) . '</li>' : '') .
    (isset($ops['upcoming']) ? '<li class="ds-list-item-sm"><strong>Départs à venir :</strong> ' . e($ops['upcoming']) . ' (dont ' . e($ops['unassigned']) . ' sans bus)' . ($ops['unassigned'] > 0 ? ' — <a href="/departs?status=planned&amp;unassigned=1">À affecter</a>' : '') . '</li>' : '') .
    '</ul>',
], null) ?>
<?php endif; ?>

<?php if ($finances !== null): ?>
<section>
    <h2>Finances</h2>
    <ul>
        <li>Recettes du mois en cours : <strong class="num"><?= e(\App\Repositories\FinanceRepository::formatDzd((float) $finances['income'])) ?></strong></li>
        <li>Dépenses du mois en cours : <strong class="num"><?= e(\App\Repositories\FinanceRepository::formatDzd((float) $finances['expense'])) ?></strong></li>
        <li>Résultat net du mois en cours : <strong class="num"><?= e(\App\Repositories\FinanceRepository::formatDzd((float) $finances['net'])) ?></strong></li>
    </ul>
    <p>
        <a href="/finances">Tableau de bord financier</a>
        <?php if ($user->can('finances.view')): ?> · <a href="/finances/transactions">Transactions</a><?php endif; ?>
        <?php if ($user->can('finances.create')): ?> · <a href="/finances/transactions/nouvelle">Nouvelle transaction</a><?php endif; ?>
    </p>
</section>
<?php endif; ?>

<section>
    <h2>Accès rapide</h2>
    <ul>
        <?php if ($user->can('network.view')): ?>
            <li><a href="/arrets">Arrêts</a> · <a href="/lignes">Lignes</a></li>
        <?php endif; ?>
        <?php if ($user->can('services.view')): ?>
            <li><a href="/services">Services (horaires récurrents)</a></li>
        <?php endif; ?>
        <?php if ($user->can('departures.view')): ?>
            <li><a href="/departs">Départs et affectations</a></li>
        <?php endif; ?>
        <?php if ($user->can('buses.view')): ?>
            <li><a href="/bus">Bus</a></li>
        <?php endif; ?>
        <?php if ($user->can('drivers.view')): ?>
            <li><a href="/chauffeurs">Chauffeurs</a></li>
        <?php endif; ?>
        <?php if ($user->can('maintenance.view')): ?>
            <li><a href="/maintenances">Maintenance</a></li>
        <?php endif; ?>
        <?php if ($user->can('compliance.view')): ?>
            <li><a href="/assurances">Assurances</a> · <a href="/controles-techniques">Contrôles techniques</a></li>
        <?php endif; ?>
        <?php if ($user->can('fuel.view')): ?>
            <li><a href="/carburant">Carburant</a></li>
        <?php elseif ($user->can('fuel.create_own')): ?>
            <li><a href="/carburant/nouveau">Saisir un plein de carburant</a></li>
        <?php endif; ?>
        <?php if ($user->can('incidents.view') || $user->can('incidents.view_own')): ?>
            <li><a href="/incidents">Incidents</a><?php if ($user->can('incidents.create') || $user->can('incidents.report')): ?> · <a href="/incidents/nouveau">Déclarer un incident</a><?php endif; ?></li>
        <?php elseif ($user->can('incidents.report')): ?>
            <li><a href="/incidents/nouveau">Déclarer un incident</a></li>
        <?php endif; ?>
        <?php if ($user->can('documents.view')): ?>
            <li><a href="/documents">Documents</a></li>
        <?php endif; ?>
        <?php if ($user->roleCode() === 'company_admin'): ?>
            <li><a href="/utilisateurs">Utilisateurs &amp; Comptes</a></li>
        <?php endif; ?>
        <?php if ($user->can('finances.view') || $user->can('stats.view_all') || $user->can('stats.view_finance')): ?>
            <li><a href="/finances">Finances</a></li>
        <?php endif; ?>
    </ul>
</section>
