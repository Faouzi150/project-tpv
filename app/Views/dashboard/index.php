<?php
/**
 * @var App\Core\AuthUser $user
 * @var App\Core\Tenant $tenant
 * @var array<string, mixed> $usage résultat de SubscriptionRepository::usage()
 * @var int $stopsCount
 */
$sub     = $usage['subscription'];
$quotaOf = static fn (array $q): string => $q['used'] . ' / ' . ($q['limit'] === null ? 'illimité' : (string) $q['limit']);
?>
<header>
    <h1>Tableau de bord : <?= e($tenant->name()) ?></h1>
    <p>Connecté en tant que <strong><?= e($user->fullName()) ?></strong> (<em><?= e($user->roleName()) ?></em>)</p>
    <form method="post" action="/logout">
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
        <li>
            Formule :
            <?php if ($sub === null): ?>
                <strong>aucun abonnement actif</strong>
            <?php else: ?>
                <strong><?= e($sub['plan_name']) ?></strong> (statut : <?= e($sub['status']) ?>)
            <?php endif; ?>
        </li>
        <li>Bus : <strong><?= e($quotaOf($usage['buses'])) ?></strong></li>
        <li>Chauffeurs : <strong><?= e($quotaOf($usage['drivers'])) ?></strong></li>
        <li>Arrêts enregistrés : <strong><?= e((string) $stopsCount) ?></strong></li>
    </ul>
</section>

<?php if ($user->can('buses.view') || $user->can('drivers.view')): ?>
<section>
    <h2>Flotte</h2>
    <ul>
        <?php if ($user->can('buses.view')): ?>
            <li><a href="/bus">Gérer les bus</a></li>
        <?php endif; ?>
        <?php if ($user->can('drivers.view')): ?>
            <li><a href="/chauffeurs">Gérer les chauffeurs</a></li>
        <?php endif; ?>
    </ul>
</section>
<?php endif; ?>
