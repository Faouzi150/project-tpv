<?php
/**
 * @var string $active 'bus' ou 'drivers'
 * @var App\Core\AuthUser $user
 */
?>
<header>
    <nav aria-label="Navigation principale">
        <a href="/dashboard">Tableau de bord</a>
        <?php if ($user->can('buses.view')): ?>
            | <a href="/bus"<?= $active === 'bus' ? ' aria-current="page"' : '' ?>>Bus</a>
        <?php endif; ?>
        <?php if ($user->can('drivers.view')): ?>
            | <a href="/chauffeurs"<?= $active === 'drivers' ? ' aria-current="page"' : '' ?>>Chauffeurs</a>
        <?php endif; ?>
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
