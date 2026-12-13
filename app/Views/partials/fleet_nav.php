<?php
/**
 * Navigation principale de l'espace entreprise (liens limités aux permissions de l'utilisateur).
 * @var string $active 'stops' | 'routes' | 'services' | 'departures' | 'bus' | 'drivers'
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
?>
<header>
    <nav aria-label="Navigation principale">
        <a href="/dashboard">Tableau de bord</a>
        <?php foreach ($links as [$key, $href, $label]): ?>
            | <a href="<?= e($href) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <p>
        Connecté en tant que <strong><?= e($user->fullName()) ?></strong> (<?= e($user->roleName()) ?>)
    </p>
    <form method="post" action="/logout">
        <?= csrf_field() ?>
        <button type="submit">Déconnexion</button>
    </form>
</header>
<hr>
