<?php
/**
 * Page « Comptes chauffeurs » (administrateurs d'entreprise uniquement, garde par route) :
 * état des comptes de connexion des chauffeurs, création de compte, réinitialisation du
 * mot de passe et activation/désactivation. La fiche chauffeur et son historique ne sont
 * jamais supprimés par ces actions.
 *
 * @var App\Core\AuthUser $user
 * @var list<array<string, mixed>> $rows chauffeurs avec état de compte et dernière action d'audit
 * @var list<array<string, mixed>> $available chauffeurs sans compte (disponibles dans le formulaire)
 * @var array<string, string> $old
 * @var array<string, string> $errors
 */
$val = static fn (string $k): string => (string) ($old[$k] ?? '');
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert" class="field-error">' . e($errors[$k]) . '</span>' : '';
$fmtDate = static function (mixed $dt): string {
    if ($dt === null || $dt === '') {
        return '—';
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $dt);
    return $d !== false ? $d->format('d/m/Y H:i') : (string) $dt;
};
$actionLabels = [
    'driver.account_created'  => 'Compte créé',
    'driver.password_reset'   => 'Mot de passe réinitialisé',
    'driver.account_toggled'  => 'Statut modifié',
];
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'drivers', 'user' => $user], null) ?>

<h1>Comptes chauffeurs</h1>

<p>Réservé aux administrateurs de l’entreprise. Un compte actif (rôle « Chauffeur ») permet au chauffeur de se connecter et de saisir ses pleins, déclarer ses incidents et consulter ses départs.</p>
<p><a href="/chauffeurs">← Tous les chauffeurs</a></p>

<?php if (isset($errors['_global'])): ?>
    <p role="alert" class="form-error"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<section>
    <h2>Créer un compte chauffeur</h2>
    <?php if ($available === []): ?>
        <p class="empty">Tous les chauffeurs de l’entreprise possèdent déjà un compte de connexion.</p>
    <?php else: ?>
        <form method="post" action="/chauffeurs/comptes">
            <?= csrf_field() ?>
            <p>
                <label>Fiche chauffeur *
                    <select name="driver_id" required>
                        <option value="">— Choisir un chauffeur sans compte —</option>
                        <?php foreach ($available as $d): ?>
                            <option value="<?= e($d['id']) ?>"<?= $val('driver_id') === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['last_name']) ?> <?= e($d['first_name']) ?> (permis <?= e($d['license_number']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label><?= $err('driver_id') ?>
            </p>
            <p><label>Adresse email *
                <input type="email" name="email" required maxlength="190" autocomplete="off" value="<?= e($val('email')) ?>"></label><?= $err('email') ?></p>
            <p><label>Mot de passe *
                <input type="password" name="password" required minlength="12" autocomplete="new-password"></label><?= $err('password') ?></p>
            <p><label>Confirmation du mot de passe *
                <input type="password" name="password_confirmation" required autocomplete="new-password"></label></p>
            <button type="submit">Créer le compte</button>
        </form>
    <?php endif; ?>
</section>

<section>
    <h2>État des comptes</h2>
    <?php if ($rows === []): ?>
        <p class="empty">Aucun chauffeur pour le moment. <a href="/chauffeurs/nouveau">Ajouter un chauffeur</a></p>
    <?php else: ?>
        <div class="table-wrap">
        <table border="1">
            <thead>
                <tr><th>Chauffeur</th><th>Compte</th><th>Email</th><th>Dernière action</th><th>Actions</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $d): ?>
                <tr>
                    <td><strong><?= e($d['last_name']) ?> <?= e($d['first_name']) ?></strong><br><small>Permis <?= e($d['license_number']) ?></small></td>
                    <td>
                        <?php if ($d['user_id'] === null): ?>
                            <span class="badge badge-neutral">Sans compte</span>
                        <?php elseif ($d['account_status'] === 'active'): ?>
                            <span class="badge badge-success">Compte actif</span>
                        <?php elseif ($d['account_status'] === 'disabled'): ?>
                            <span class="badge badge-danger">Désactivé</span>
                        <?php else: ?>
                            <span class="badge badge-warning">En attente</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($d['account_email'] ?? '—') ?></td>
                    <td>
                        <?php if (($d['last_action'] ?? null) !== null): ?>
                            <?= e($actionLabels[$d['last_action']] ?? $d['last_action']) ?> le <?= e($fmtDate($d['last_action_at'] ?? null)) ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($d['user_id'] !== null): ?>
                            <details>
                                <summary>Réinitialiser le mot de passe</summary>
                                <form method="post" action="/chauffeurs/comptes/<?= e((int) $d['user_id']) ?>/mot-de-passe">
                                    <?= csrf_field() ?>
                                    <label>Nouveau mot de passe *
                                        <input type="password" name="password" required minlength="12" autocomplete="new-password"></label>
                                    <label>Confirmation *
                                        <input type="password" name="password_confirmation" required autocomplete="new-password"></label>
                                    <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Je confirme la réinitialisation du mot de passe</label>
                                    <button type="submit">Réinitialiser</button>
                                </form>
                            </details>
                            <form method="post" action="/chauffeurs/comptes/<?= e((int) $d['user_id']) ?>/statut">
                                <?= csrf_field() ?>
                                <?php if ($d['account_status'] === 'active'): ?>
                                    <input type="hidden" name="status" value="disabled">
                                    <button type="submit">Désactiver l’accès</button>
                                <?php else: ?>
                                    <input type="hidden" name="status" value="active">
                                    <button type="submit">Réactiver l’accès</button>
                                <?php endif; ?>
                            </form>
                        <?php else: ?>
                            <small>Création via le formulaire ci-dessus</small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</section>
