<?php
/**
 * Navigation principale de l'espace entreprise (liens limités aux permissions de l'utilisateur).
 * @var string $active clé du lien actif : stops, routes, services, departures, bus, drivers, maintenance, insurances,
 *                     inspections, fuel, incidents, documents, alerts, finances
 * @var App\Core\AuthUser $user
 */
$links = [];
if ($user->can('network.view')) {
    $links[] = ['stops', '/arrets', 'Arrêts'];
    $links[] = ['routes', '/lignes', 'Lignes'];
}
if ($user->can('services.view')) {
    $links[] = ['services', '/services', 'Services'];
}
if ($user->can('departures.view')) {
    $links[] = ['departures', '/departs', 'Départs'];
}
if ($user->can('buses.view')) {
    $links[] = ['bus', '/bus', 'Bus'];
}
if ($user->can('drivers.view')) {
    $links[] = ['drivers', '/chauffeurs', 'Chauffeurs'];
}
if ($user->roleCode() === 'company_admin') {
    $links[] = ['users', '/utilisateurs', 'Utilisateurs'];
}
if ($user->can('maintenance.view')) {
    $links[] = ['maintenance', '/maintenances', 'Maintenance'];
}
if ($user->can('compliance.view')) {
    $links[] = ['insurances', '/assurances', 'Assurances'];
    $links[] = ['inspections', '/controles-techniques', 'Contrôles techniques'];
}
if ($user->can('fuel.view')) {
    $links[] = ['fuel', '/carburant', 'Carburant'];
} elseif ($user->can('fuel.create_own')) {
    $links[] = ['fuel', '/carburant/nouveau', 'Saisir un plein'];
}
if ($user->can('incidents.view') || $user->can('incidents.view_own')) {
    $links[] = ['incidents', '/incidents', 'Incidents'];
} elseif ($user->can('incidents.report')) {
    $links[] = ['incidents', '/incidents/nouveau', 'Déclarer un incident'];
}
if ($user->can('documents.view')) {
    $links[] = ['documents', '/documents', 'Documents'];
}
if ($user->can('finances.view') || $user->can('stats.view_all') || $user->can('stats.view_finance')) {
    $links[] = ['finances', '/finances', 'Finances'];
}
if ($user->can('maintenance.view') || $user->can('compliance.view') || $user->can('stats.view_fleet') || $user->can('stats.view_all')) {
    $links[] = ['alerts', '/alertes', 'Alertes'];
}
?>
<header class="site-header">
    <?php /* Tiroir mobile en CSS pur (Lot 8) : la case pilote l'affichage de la navigation ≤760px. */ ?>
    <input type="checkbox" id="nav-toggle" class="nav-toggle">
    <label for="nav-toggle" class="nav-toggle-btn">☰ Menu</label>
    <nav class="main-nav" aria-label="Navigation principale">
        <a href="/dashboard">Tableau de bord</a>
        <?php foreach ($links as [$key, $href, $label]): ?>
            <a href="<?= e($href) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <p class="nav-user">
        Connecté en tant que <strong><?= e($user->fullName()) ?></strong> (<?= e($user->roleName()) ?>)
    </p>
    <form method="post" action="/logout" class="nav-logout">
        <?= csrf_field() ?>
        <button type="submit">Déconnexion</button>
    </form>
</header>
