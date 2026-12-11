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
<header>
    <h1>Espace Administration Plateforme</h1>
    <p>Connecté en tant que <strong><?= e($user->fullName()) ?></strong> (<em><?= e($user->roleName()) ?></em> - <?= e($user->email()) ?>)</p>
    <form method="post" action="/logout" style="display:inline;">
        <?= csrf_field() ?>
        <button type="submit">Déconnexion</button>
    </form>
</header>

<hr>

<section>
    <h2>Statistiques globales</h2>
    <ul>
        <li>Entreprises inscrites au total : <strong><?= e((string) $companiesCount) ?></strong></li>
        <li>Entreprises en attente de validation : <strong><?= e((string) count($pendingCompanies)) ?></strong></li>
        <li>Formules d'abonnement actives : <strong><?= e((string) $plansCount) ?></strong></li>
    </ul>
</section>

<section style="margin-top: 2em;">
    <h2 style="color: #b22222;">⏳ Entreprises en attente de validation (<?= count($pendingCompanies) ?>)</h2>
    <?php if ($pendingCompanies === []): ?>
        <p><em>Aucune entreprise en attente d'approbation.</em></p>
    <?php else: ?>
        <table border="1" cellpadding="8" cellspacing="0" style="border-collapse: collapse; width: 100%;">
            <thead>
                <tr style="background: #f9f9f9;">
                    <th>ID</th>
                    <th>Entreprise</th>
                    <th>RC / Ville</th>
                    <th>Responsable / Contact</th>
                    <th>Date demande</th>
                    <th>Action d'activation</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pendingCompanies as $p): ?>
                    <tr>
                        <td><strong><?= e((string) $p['id']) ?></strong></td>
                        <td>
                            <strong><?= e((string) $p['name']) ?></strong><br>
                            <small><?= e((string) $p['email']) ?></small>
                        </td>
                        <td>
                            RC : <?= e((string) ($p['registration_no'] ?? 'Non renseigné')) ?><br>
                            Ville : <?= e((string) $p['city']) ?>
                        </td>
                        <td>
                            <?= e((string) $p['first_name'] . ' ' . $p['last_name']) ?><br>
                            <small><?= e((string) $p['admin_email']) ?></small><br>
                            <small><?= e((string) ($p['admin_phone'] ?? '')) ?></small>
                        </td>
                        <td><?= e((string) $p['created_at']) ?></td>
                        <td>
                            <form method="post" action="/admin/companies/activate" style="margin-bottom: 0.5em;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="target_company_id" value="<?= e((string) $p['id']) ?>">
                                <label>Formule :
                                    <select name="plan_code" required>
                                        <?php foreach ($plans as $plan): ?>
                                            <option value="<?= e((string) $plan['code']) ?>" <?= $plan['code'] === 'pro' ? 'selected' : '' ?>>
                                                <?= e((string) $plan['name']) ?> (<?= e((string) $plan['price_monthly']) ?> <?= e((string) $plan['currency']) ?>/mois)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <button type="submit" style="background: green; color: white; padding: 4px 8px; cursor: pointer;">
                                    ✅ Valider & Activer
                                </button>
                            </form>

                            <form method="post" action="/admin/companies/reject" onsubmit="return confirm('Confirmer le refus de cette entreprise ?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="target_company_id" value="<?= e((string) $p['id']) ?>">
                                <button type="submit" style="background: #c00; color: white; padding: 2px 6px; font-size: 0.85em; cursor: pointer;">
                                    ❌ Refuser
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section style="margin-top: 2em;">
    <h2>🏢 Entreprises actives (Récents)</h2>
    <?php if ($activeCompanies === []): ?>
        <p>Aucune entreprise active pour le moment.</p>
    <?php else: ?>
        <table border="1" cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%;">
            <thead>
                <tr style="background: #f0f8ff;">
                    <th>ID</th>
                    <th>Nom</th>
                    <th>Email</th>
                    <th>Ville</th>
                    <th>Statut</th>
                    <th>Activée le</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($activeCompanies as $c): ?>
                    <tr>
                        <td><?= e((string) $c['id']) ?></td>
                        <td><strong><?= e((string) $c['name']) ?></strong></td>
                        <td><?= e((string) $c['email']) ?></td>
                        <td><?= e((string) $c['city']) ?></td>
                        <td><span style="color: green; font-weight: bold;">Actif</span></td>
                        <td><?= e((string) ($c['activated_at'] ?? $c['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
