<?php
/**
 * @var App\Core\AuthUser $user
 * @var App\Core\Tenant $tenant
 * @var int $busesCount
 * @var int $stopsCount
 */
?>
<header>
    <h1>Tableau de bord : <?= e($tenant->name()) ?></h1>
    <p>Connecté en tant que <strong><?= e($user->fullName()) ?></strong> (<em><?= e($user->roleName()) ?></em>)</p>
    <form method="post" action="/logout" style="display:inline;">
        <?= csrf_field() ?>
        <button type="submit">Déconnexion</button>
    </form>
</header>

<hr>

<section>
    <h2>Vue d'ensemble de l'entreprise</h2>
    <ul>
        <li>Identifiant Entreprise (Tenant ID) : <strong><?= e((string) $tenant->id()) ?></strong></li>
        <li>Fuseau horaire : <?= e($tenant->timezone()) ?></li>
        <li>Devise : <?= e($tenant->currency()) ?></li>
        <li>Bus dans la flotte (actifs) : <strong><?= e((string) $busesCount) ?></strong></li>
        <li>Arrêts enregistrés : <strong><?= e((string) $stopsCount) ?></strong></li>
    </ul>
</section>

<?php if ($user->can('buses.view')): ?>
<section>
    <h3>Accès Flotte</h3>
    <p>Vous disposez de la permission <code>buses.view</code>.</p>
</section>
<?php endif; ?>
