<?php
/**
 * Tableau de bord de l'administration plateforme (Super Admin).
 *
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
    ]) .
    '</form>' .
    '</div>',
], null) ?>

<div class="ds-grid ds-grid-3 ds-mb-4">
    <?= \App\Core\View::render('partials/key-metric', [
        'label' => 'Entreprises inscrites',
        'value' => (string) $companiesCount,
        'icon' => '🏢',
    ], null) ?>
    <?= \App\Core\View::render('partials/key-metric', [
        'label' => 'En attente de validation',
        'value' => (string) count($pendingCompanies),
        'icon' => '⏳',
    ], null) ?>
    <?= \App\Core\View::render('partials/key-metric', [
        'label' => 'Plans disponibles',
        'value' => (string) $plansCount,
        'icon' => '📋',
    ], null) ?>
</div>

<section>
    <h2>Entreprises en attente de validation (<?= count($pendingCompanies) ?>)</h2>
    <?php if ($pendingCompanies === []): ?>
        <p class="empty">Aucune entreprise en attente de validation.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Entreprise</th>
                        <th>RC / Ville</th>
                        <th>Responsable / Contact</th>
                        <th>Date d'inscription</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingCompanies as $company): ?>
                        <tr>
                            <td>
                                <strong><?= e((string) ($company['name'] ?? '')) ?></strong><br>
                                <small><?= e((string) ($company['email'] ?? '')) ?></small>
                            </td>
                            <td>
                                <?= e((string) ($company['registration_no'] ?? '—')) ?><br>
                                <small><?= e((string) ($company['city'] ?? '—')) ?></small>
                            </td>
                            <td>
                                <?= e(trim((string) ($company['first_name'] ?? '') . ' ' . (string) ($company['last_name'] ?? ''))) ?><br>
                                <small><?= e((string) ($company['admin_email'] ?? '')) ?></small>
                                <?php if (!empty($company['admin_phone'])): ?>
                                    <br><small><?= e((string) $company['admin_phone']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) ($company['created_at'] ?? '—')) ?></td>
                            <td>
                                <?php if ($user->can('platform.companies.activate')): ?>
                                <form method="post" action="/admin/companies/activate">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="target_company_id" value="<?= e((int) $company['id']) ?>">
                                    <label>
                                        Plan
                                        <select name="plan_code" required>
                                            <?php foreach ($plans as $plan): ?>
                                                <option value="<?= e((string) $plan['code']) ?>">
                                                    <?= e((string) $plan['name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <button type="submit" class="ds-btn ds-btn-primary ds-btn-sm">Activer</button>
                                </form>
                                <?php endif; ?>
                                <?php if ($user->can('platform.companies.suspend')): ?>
                                <form method="post" action="/admin/companies/reject">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="target_company_id" value="<?= e((int) $company['id']) ?>">
                                    <input type="text" name="reason" placeholder="Motif du refus (optionnel)">
                                    <button type="submit" class="ds-btn ds-btn-danger ds-btn-sm">Refuser</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section>
    <h2>Entreprises actives (<?= count($activeCompanies) ?>)</h2>
    <?php if ($activeCompanies === []): ?>
        <p class="empty">Aucune entreprise active pour le moment.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Entreprise</th>
                        <th>Email</th>
                        <th>Ville</th>
                        <th>Statut</th>
                        <th>Activée le</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($activeCompanies as $company): ?>
                        <tr>
                            <td><strong><?= e((string) ($company['name'] ?? '')) ?></strong></td>
                            <td><?= e((string) ($company['email'] ?? '—')) ?></td>
                            <td><?= e((string) ($company['city'] ?? '—')) ?></td>
                            <td><?= \App\Core\View::render('partials/ds-badge', ['label' => 'Active', 'variant' => 'success'], null) ?></td>
                            <td><?= e((string) ($company['activated_at'] ?? $company['created_at'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
