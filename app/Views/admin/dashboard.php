<?php
/**
 * @var App\Core\AuthUser $user
 * @var int $companiesCount
 * @var int $plansCount
 * @var list<array<string, mixed>> $companies
 */
?>
<header>
    <h1>Espace Administration Plateforme</h1>
    <p>Super Administrateur : <strong><?= e($user->fullName()) ?></strong> (<?= e($user->email()) ?>)</p>
    <form method="post" action="/logout" style="display:inline;">
        <?= csrf_field() ?>
        <button type="submit">Déconnexion</button>
    </form>
</header>

<hr>

<section>
    <h2>Statistiques globales</h2>
    <ul>
        <li>Entreprises clientes : <strong><?= e((string) $companiesCount) ?></strong></li>
        <li>Formules d'abonnement actives : <strong><?= e((string) $plansCount) ?></strong></li>
    </ul>
</section>

<section>
    <h2>Dernières entreprises inscrites</h2>
    <?php if ($companies === []): ?>
        <p>Aucune entreprise enregistrée.</p>
    <?php else: ?>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Nom</th>
                    <th>Email</th>
                    <th>Statut</th>
                    <th>Date de création</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($companies as $c): ?>
                    <tr>
                        <td><?= e((string) $c['id']) ?></td>
                        <td><?= e((string) $c['name']) ?></td>
                        <td><?= e((string) $c['email']) ?></td>
                        <td><?= e((string) $c['status']) ?></td>
                        <td><?= e((string) $c['created_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
