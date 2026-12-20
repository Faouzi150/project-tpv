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
/* Compteurs en badges (Lot 8) : uniquement des entiers et des libellés fixes, sortie brute assumée. */
$alertLine = static fn (array $c): string => $c['total'] === 0
    ? 'aucune alerte'
    : '<span class="badge badge-critical">' . (int) $c['critical'] . '</span> critique(s), '
    . '<span class="badge badge-warning">' . (int) $c['warning'] . '</span> à surveiller'
    . ($c['info'] > 0 ? ', <span class="badge badge-info">' . (int) $c['info'] . '</span> information(s)' : '');
?>
<header class="site-header">
    <h1>Tableau de bord : <?= e($tenant->name()) ?></h1>
    <p class="nav-user">Connecté en tant que <strong><?= e($user->fullName()) ?></strong> (<em><?= e($user->roleName()) ?></em>)</p>
    <form method="post" action="/logout" class="nav-logout">
        <?= csrf_field() ?>
        <button type="submit">Déconnexion</button>
    </form>
</header>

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

<?php if ($fleet !== []): ?>
<section>
    <h2>Parc : alertes et suivi</h2>
    <ul>
        <?php if (isset($fleet['maintenance'])): ?>
            <li>Vidange (tous les 5 000 km) : <strong><?= $alertLine($fleet['maintenance']) ?></strong></li>
        <?php endif; ?>
        <?php if (isset($fleet['compliance'])): ?>
            <li>Assurances, contrôles techniques et permis : <strong><?= $alertLine($fleet['compliance']) ?></strong></li>
        <?php endif; ?>
        <?php if (isset($fleet['maintenance_open'])): ?>
            <li>Maintenances : <strong><?= e($fleet['maintenance_open']['in_progress']) ?></strong> en cours, <strong><?= e($fleet['maintenance_open']['planned']) ?></strong> planifiée(s)</li>
        <?php endif; ?>
        <?php if (isset($fleet['incidents'])): ?>
            <li>Incidents ouverts : <strong><?= e($fleet['incidents']['total']) ?></strong>
                (dont <?= e($fleet['incidents']['critical']) ?> critique(s), <?= e($fleet['incidents']['major']) ?> majeur(s))
                — <a href="/incidents?active=1">voir</a></li>
        <?php endif; ?>
        <?php if (isset($fleet['incidents_own'])): ?>
            <li>Vos incidents en cours : <strong><?= e($fleet['incidents_own']) ?></strong> — <a href="/incidents?active=1">voir</a></li>
        <?php endif; ?>
    </ul>
    <?php if (isset($fleet['maintenance']) || isset($fleet['compliance'])): ?>
        <p><a href="/alertes">Voir toutes les alertes du parc</a></p>
    <?php endif; ?>
</section>
<?php endif; ?>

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
