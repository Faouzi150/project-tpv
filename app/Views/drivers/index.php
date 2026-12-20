<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array{used: int, limit: int|null} $quota
 * @var string|null $plan
 * @var array<string, bool> $can
 * @var array<string, string> $statusLabels
 * @var string $today  AAAA-MM-JJ (fuseau de l'entreprise)
 * @var string $soon   AAAA-MM-JJ (aujourd'hui + 30 jours)
 */
$pageUrl = static fn (array $filters, int $page): string => '/chauffeurs?' . http_build_query(
    array_filter(['q' => $filters['q'], 'status' => $filters['status'], 'page' => $page], static fn ($v) => $v !== '')
);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'drivers', 'user' => $user], null) ?>

<h1>Chauffeurs</h1>

<p>
    Chauffeurs utilisés : <strong><?= e($quota['used']) ?> / <?= $quota['limit'] === null ? 'illimité' : e($quota['limit']) ?></strong>
    <?php if ($plan !== null): ?>(formule <?= e($plan) ?>)<?php endif; ?>
</p>

<?php if ($user->roleCode() === 'company_admin'): ?>
    <p><a href="/utilisateurs?role=driver">Comptes chauffeurs (espace Utilisateurs &amp; Comptes)</a></p>
<?php endif; ?>

<?php if ($can['create']): ?>
    <p><a href="/chauffeurs/nouveau">+ Ajouter un chauffeur</a></p>
<?php endif; ?>

<form method="get" action="/chauffeurs">
    <label>Recherche
        <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nom, prénom, permis, téléphone">
    </label>
    <label>Statut
        <select name="status">
            <option value="">Tous</option>
            <?php foreach ($statusLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($filters['q'] !== '' || $filters['status'] !== ''): ?>
        <a href="/chauffeurs">Réinitialiser</a>
    <?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p><em>Aucun chauffeur<?= ($filters['q'] !== '' || $filters['status'] !== '') ? ' ne correspond à ces critères' : ' enregistré pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> chauffeur(s).</p>
    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
            <tr>
                <th>Nom</th>
                <th>Téléphone</th>
                <th>Permis</th>
                <th>Expiration du permis</th>
                <th>Embauché le</th>
                <th>Statut</th>
                <?php if ($can['edit']): ?><th>Actions</th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($result['items'] as $d): ?>
                <?php $expires = (string) $d['license_expires_on']; ?>
                <tr>
                    <td><strong><?= e($d['last_name']) ?></strong> <?= e($d['first_name']) ?></td>
                    <td><?= e($d['phone']) ?></td>
                    <td><?= e($d['license_number']) ?><?= $d['license_category'] !== null ? ' (cat. ' . e($d['license_category']) . ')' : '' ?></td>
                    <td>
                        <?= e($expires) ?>
                        <?php if ($expires < $today): ?>
                            <strong>— EXPIRÉ</strong>
                        <?php elseif ($expires <= $soon): ?>
                            <strong>— expire bientôt</strong>
                        <?php endif; ?>
                    </td>
                    <td><?= e($d['hired_on']) ?></td>
                    <td><?= e($statusLabels[$d['status']] ?? $d['status']) ?></td>
                    <?php if ($can['edit']): ?>
                        <td><a href="/chauffeurs/<?= e($d['id']) ?>/modifier">Modifier</a></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($result['pages'] > 1): ?>
        <nav aria-label="Pagination">
            <p>
                Page <?= e($result['page']) ?> sur <?= e($result['pages']) ?>
                <?php if ($result['page'] > 1): ?>
                    | <a href="<?= e($pageUrl($filters, $result['page'] - 1)) ?>">Précédent</a>
                <?php endif; ?>
                <?php if ($result['page'] < $result['pages']): ?>
                    | <a href="<?= e($pageUrl($filters, $result['page'] + 1)) ?>">Suivant</a>
                <?php endif; ?>
            </p>
        </nav>
    <?php endif; ?>
<?php endif; ?>
