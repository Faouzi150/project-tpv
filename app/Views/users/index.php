<?php
/**
 * Console « Utilisateurs & Comptes » (administrateurs d'entreprise uniquement, garde par route) :
 * liste filtrable des comptes de connexion, création de compte (avec rattachement éventuel
 * à une fiche chauffeur), réinitialisation du mot de passe et activation/désactivation.
 * La fiche chauffeur et son historique ne sont jamais supprimés par ces actions.
 *
 * @var App\Core\AuthUser $user
 * @var list<array<string, mixed>> $users comptes filtrés (avec rôle et fiche liée éventuelle)
 * @var list<array<string, string>> $roles rôles attribuables à la création
 * @var list<array<string, mixed>> $driverSheets fiches chauffeurs sans compte (sélecteur de liaison)
 * @var string $filterRole all|driver|accountant|other
 * @var string $filterQuery
 * @var array<string, string> $old
 * @var array<string, string> $errors
 */
$val = static fn (string $k): string => (string) ($old[$k] ?? '');
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert" class="field-error">' . e($errors[$k]) . '</span>' : '';
$currentUserId = $user->id();
$filterParams  = ['list_role' => $filterRole, 'list_q' => $filterQuery];
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'users', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Utilisateurs &amp; Comptes 👥',
    'icon' => '👥',
    'subtitle' => 'Créez les comptes de connexion de vos chauffeurs, comptables et autres collaborateurs.',
    'content' =>
    '<p>Réservé aux administrateurs de l’entreprise. Créez les comptes de connexion de vos chauffeurs, comptables et autres collaborateurs, réinitialisez leurs mots de passe et activez/désactivez leurs accès — sans jamais supprimer les fiches ni l’historique.</p>' .
    '<p><a href="/chauffeurs">🚌 Chauffeurs</a> · <a href="/finances">💰 Finances</a></p>',
], null) ?>

<?php if (isset($errors['_global'])): ?>
    <p role="alert" class="form-error"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<section>
    <h2>Créer un compte</h2>
    <form method="post" action="/utilisateurs">
        <?= csrf_field() ?>
        <p>
            <label>Prénom *
                <input type="text" name="first_name" required maxlength="80" autocomplete="off" value="<?= e($val('first_name')) ?>">
            </label><?= $err('first_name') ?>
            <label>Nom *
                <input type="text" name="last_name" required maxlength="80" autocomplete="off" value="<?= e($val('last_name')) ?>">
            </label><?= $err('last_name') ?>
        </p>
        <p><label>Adresse email *
            <input type="email" name="email" required maxlength="190" autocomplete="off" value="<?= e($val('email')) ?>"></label><?= $err('email') ?></p>
        <p><label>Rôle *
            <select name="role" required>
                <option value="">— Choisir un rôle —</option>
                <?php foreach ($roles as $r): ?>
                    <option value="<?= e($r['code']) ?>"<?= $val('role') === (string) $r['code'] ? ' selected' : '' ?>><?= e($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label><?= $err('role') ?></p>
        <p>
            <label>Fiche chauffeur à lier (rôle Chauffeur uniquement)
                <select name="driver_id">
                    <option value="">— Aucune fiche (compte non lié) —</option>
                    <?php foreach ($driverSheets as $d): ?>
                        <option value="<?= e($d['id']) ?>"<?= $val('driver_id') === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['last_name']) ?> <?= e($d['first_name']) ?> (permis <?= e($d['license_number']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label><?= $err('driver_id') ?>
            <br><small>Si le rôle « Chauffeur » est choisi, la fiche sélectionnée sera rattachée au compte dans la même opération.</small>
        </p>
        <p><label>Mot de passe *
            <input type="password" name="password" required minlength="12" autocomplete="new-password"></label><?= $err('password') ?></p>
        <p><label>Confirmation du mot de passe *
            <input type="password" name="password_confirmation" required autocomplete="new-password"></label></p>
        <button type="submit">Créer le compte</button>
    </form>
</section>

<section>
    <h2>Comptes de l’entreprise</h2>

    <form method="get" action="/utilisateurs">
        <p>
            <label>Rôle
                <select name="role">
                    <option value="all"<?= $filterRole === 'all' ? ' selected' : '' ?>>Tous les utilisateurs</option>
                    <option value="driver"<?= $filterRole === 'driver' ? ' selected' : '' ?>>Chauffeurs</option>
                    <option value="accountant"<?= $filterRole === 'accountant' ? ' selected' : '' ?>>Comptables</option>
                    <option value="other"<?= $filterRole === 'other' ? ' selected' : '' ?>>Autres</option>
                </select>
            </label>
            <label>Recherche (nom ou email)
                <input type="search" name="q" maxlength="100" value="<?= e($filterQuery) ?>">
            </label>
            <button type="submit">Filtrer</button>
            <?php if ($filterRole !== 'all' || $filterQuery !== ''): ?>
                <a href="/utilisateurs">Réinitialiser les filtres</a>
            <?php endif; ?>
        </p>
    </form>

    <?php if ($users === []): ?>
        <p class="empty">Aucun utilisateur ne correspond à ces critères.</p>
    <?php else: ?>
        <p><small><?= e(count($users)) ?> utilisateur(s) affiché(s).</small></p>
        <div class="table-wrap">
        <table border="1">
            <thead>
                <tr><th>Nom complet</th><th>Email</th><th>Rôle</th><th>Statut</th><th>Fiche chauffeur liée</th><th>Actions</th></tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><strong><?= e($u['last_name']) ?> <?= e($u['first_name']) ?></strong><?php if ((int) $u['id'] === $currentUserId): ?> <small>(vous)</small><?php endif; ?></td>
                    <td><?= e($u['email']) ?></td>
                    <td>
                        <?php if (($u['role_name'] ?? null) !== null): ?>
                            <span class="ds-badge ds-badge-neutral"><?= e($u['role_name']) ?></span>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($u['status'] === 'active'): ?>
                            <span class="ds-badge ds-badge-success">Actif ✅</span>
                        <?php elseif ($u['status'] === 'disabled'): ?>
                            <span class="ds-badge ds-badge-danger">Désactivé ❌</span>
                        <?php else: ?>
                            <span class="ds-badge ds-badge-warning">En attente ⏳</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (($u['role_code'] ?? null) === 'driver'): ?>
                            <?php if (($u['driver_sheet_id'] ?? null) !== null): ?>
                                <span class="ds-badge ds-badge-success">Lié ✅</span><br><small><?= e($u['sheet_last_name']) ?> <?= e($u['sheet_first_name']) ?></small>
                            <?php else: ?>
                                <span class="ds-badge ds-badge-warning">Non lié ⚠️</span>
                            <?php endif; ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td>
                        <details>
                            <summary>Réinitialiser le mot de passe</summary>
                            <form method="post" action="/utilisateurs/<?= e((int) $u['id']) ?>/mot-de-passe">
                                <?= csrf_field() ?>
                                <?php foreach ($filterParams as $k => $v): ?>
                                    <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
                                <?php endforeach; ?>
                                <label>Nouveau mot de passe *
                                    <input type="password" name="password" required minlength="12" autocomplete="new-password"></label>
                                <label>Confirmation *
                                    <input type="password" name="password_confirmation" required autocomplete="new-password"></label>
                                <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Je confirme la réinitialisation du mot de passe</label>
                                <button type="submit">Réinitialiser</button>
                            </form>
                        </details>
                        <form method="post" action="/utilisateurs/<?= e((int) $u['id']) ?>/statut">
                            <?= csrf_field() ?>
                            <?php foreach ($filterParams as $k => $v): ?>
                                <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
                            <?php endforeach; ?>
                            <?php if ($u['status'] === 'active'): ?>
                                <?php if ((int) $u['id'] === $currentUserId): ?>
                                    <small>Votre compte : désactivation impossible</small>
                                <?php else: ?>
                                    <input type="hidden" name="status" value="disabled">
                                    <button type="submit">Désactiver l’accès</button>
                                <?php endif; ?>
                            <?php elseif ($u['status'] === 'disabled'): ?>
                                <input type="hidden" name="status" value="active">
                                <button type="submit">Réactiver l’accès</button>
                            <?php else: ?>
                                <input type="hidden" name="status" value="active">
                                <button type="submit">Activer l’accès</button>
                            <?php endif; ?>
                        </form>
                        <?php if ((int) $u['id'] !== $currentUserId): ?>
                            <form method="post" action="/utilisateurs/<?= e((int) $u['id']) ?>/supprimer" data-confirm="Supprimer définitivement le compte de <?= e(trim((string) $u['first_name'] . ' ' . (string) $u['last_name'])) ?> (<?= e((string) $u['email']) ?>) ? La fiche chauffeur éventuelle sera conservée et déliée.">
                                <?= csrf_field() ?>
                                <?php foreach ($filterParams as $k => $v): ?>
                                    <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
                                <?php endforeach; ?>
                                <button type="submit" class="ds-btn ds-btn-danger ds-btn-sm">Supprimer le compte</button>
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
