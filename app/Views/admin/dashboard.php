<?php
/**
 * @var App\Core\AuthUser $user
 * @var int $companiesCount
 * @var int $plansCount
 * @var list<array<string, mixed>> $pendingCompanies
 * @var list<array<string, mixed>> $activeCompanies
 * @var list<array<string, mixed>> $plans
 */
?>
<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Espace Administration Plateforme 🛡️',
    'icon' => '🛡️',
    'subtitle' => 'Gestion des entreprises, des abonnements et des validations.',
    'content' =>
    '<div class="ds-nav-user ds-mb-1">' .
    'Connecté en tant que <strong>' . e($user->fullName()) . '</strong> (' . e($user->roleName()) . ' - ' . e($user->email()) . ')' .
    ' <form method="post" action="/logout" class="ds-nav-logout ds-ml-1">' .
    csrf_field() .
    \App\Core\View::render('partials/ds-button', [
        'label' => 'Déconnexion 🚪',
        'variant' => 'danger',
        'size' => 'sm',
        'attrs' => ['type' => 'submit'],
    ]) .
    '</form>' .
    '</div>',
], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Statistiques globales 📊',
    'icon' => '📊',
    'content' =>
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Entreprises inscrites',
        'value' => (string) $companiesCount,
        'icon' => '🏢',
    ]) .
    \App\Core\View::render('partials/key-metric', [
        'label' => 'Formules actives',
        'value' => (string) $plansCount,
        'icon' => '📋',
    ]),
], null) ?>

<section class="ds-card ds-mb-2">
    <div class="ds-card-header">
        <span class="ds-card-icon">⏳</span>
        <h2 class="ds-card-title">Demandes en attente de validation</h2>
    </div>
    <div class="ds-card-body">
        <?php if ($pendingCompanies === []): ?>
            <?= \App\Core\View::render('partials/empty-state', [
                'icon' => '✅',
                'title' => 'Aucune demande en attente',
                'subtitle' => 'Toutes les entreprises inscrites ont été traitées.',
            ]) ?>
        <?php else: ?>
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead>
                        <tr>
                            <th>Entreprise</th>
                            <th>RC / Ville</th>
                            <th>Responsable / Contact</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingCompanies as $c): ?>
                            <tr>
                                <td><strong><?= e($c['name']) ?></strong><br><?= e($c['email']) ?></td>
                                <td><?= e($c['registration_no'] ?? '—') ?><br><?= e($c['city'] ?? '—') ?></td>
                                <td><?= e(trim((string) ($c['first_name'] ?? '') . ' ' . (string) ($c['last_name'] ?? ''))) ?><br><?= e($c['admin_email'] ?? '—') ?> · <?= e($c['admin_phone'] ?? '—') ?></td>
                                <td><?= e($c['created_at'] ?? '—') ?></td>
                                <td>
                                    <form method="post" action="/admin/companies/activate" class="ds-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="target_company_id" value="<?= e($c['id']) ?>">
                                        <label>Formule
                                            <select name="plan_code" required>
                                                <?php foreach ($plans as $p): ?>
                                                    <option value="<?= e($p['code']) ?>"><?= e($p['name']) ?> (<?= e($p['price_monthly']) ?> <?= e($p['currency']) ?>/mois)</option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <?= \App\Core\View::render('partials/ds-button', [
                                            'label' => '✅ Valider & Activer',
                                            'variant' => 'primary',
                                            'size' => 'sm',
                                            'attrs' => ['type' => 'submit'],
                                        ]) ?>
                                    </form>
                                    <form method="post" action="/admin/companies/reject" class="ds-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="target_company_id" value="<?= e($c['id']) ?>">
                                        <?= \App\Core\View::render('partials/ds-button', [
                                            'label' => '❌ Refuser',
                                            'variant' => 'danger',
                                            'size' => 'sm',
                                            'attrs' => ['type' => 'submit'],
                                        ]) ?>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="ds-card ds-mb-2">
    <div class="ds-card-header">
        <span class="ds-card-icon">🏢</span>
        <h2 class="ds-card-title">Entreprises actives</h2>
    </div>
    <div class="ds-card-body">
        <?php if ($activeCompanies === []): ?>
            <p class="empty"><em>Aucune entreprise active pour le moment.</em></p>
        <?php else: ?>
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead>
                        <tr>
                            <th>Entreprise</th>
                            <th>RC / Ville</th>
                            <th>Contact</th>
                            <th>Statut</th>
                            <th>Activée le</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($activeCompanies as $c): ?>
                            <tr>
                                <td><strong><?= e($c['name']) ?></strong><br><?= e($c['email']) ?></td>
                                <td><?= e($c['registration_no'] ?? '—') ?><br><?= e($c['city'] ?? '—') ?></td>
                                <td><?= e($c['phone'] ?? '—') ?></td>
                                <td><span class="ds-badge ds-badge-success"><?= e($c['status']) ?></span></td>
                                <td><?= e($c['activated_at'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="ds-card">
    <div class="ds-card-header">
        <span class="ds-card-icon">📋</span>
        <h2 class="ds-card-title">Formules d'abonnement</h2>
    </div>
    <div class="ds-card-body">
        <?php if ($plans === []): ?>
            <p class="empty"><em>Aucune formule active.</em></p>
        <?php else: ?>
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Nom</th>
                            <th>Mensuel</th>
                            <th>Annuel</th>
                            <th>Bus</th>
                            <th>Chauffeurs</th>
                            <th>Utilisateurs</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($plans as $p): ?>
                            <tr>
                                <td><strong><?= e($p['code']) ?></strong></td>
                                <td><?= e($p['name']) ?></td>
                                <td><?= e($p['price_monthly']) ?> <?= e($p['currency']) ?></td>
                                <td><?= e($p['price_yearly']) ?> <?= e($p['currency']) ?></td>
                                <td><?= $p['max_buses'] === null ? 'Illimité' : e($p['max_buses']) ?></td>
                                <td><?= $p['max_drivers'] === null ? 'Illimité' : e($p['max_drivers']) ?></td>
                                <td><?= $p['max_users'] === null ? 'Illimité' : e($p['max_users']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
