<?php
/**
 * @var App\Core\AuthUser $user
 * @var App\Core\Tenant $tenant
 * @var array<string, mixed> $usage résultat de SubscriptionRepository::usage()
 * @var array<string, int> $ops chiffres d'exploitation (selon les permissions)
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
    </ul>
</section>

<?php if ($ops !== []): ?>
<section>
    <h2>Exploitation</h2>
    <ul>
        <?php if (isset($ops['stops'])): ?>
            <li>Arrêts : <strong><?= e($ops['stops']) ?></strong> — lignes actives : <strong><?= e($ops['routes']) ?></strong></li>
        <?php endif; ?>
        <?php if (isset($ops['services'])): ?>
            <li>Services actifs : <strong><?= e($ops['services']) ?></strong></li>
        <?php endif; ?>
        <?php if (isset($ops['upcoming'])): ?>
            <li>Départs à venir (planifiés ou affectés) : <strong><?= e($ops['upcoming']) ?></strong>
                — dont <strong><?= e($ops['unassigned']) ?></strong> sans bus
                <?php if ($ops['unassigned'] > 0): ?>(<a href="/departs?status=planned&amp;unassigned=1">à affecter</a>)<?php endif; ?>
            </li>
        <?php endif; ?>
    </ul>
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
    </ul>
</section>
