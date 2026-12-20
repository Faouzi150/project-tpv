<?php
/**
 * Catégories de transactions : liste, création (formulaire en tête de page), modification et
 * suppression logique. Les catégories système (créées à l'activation de l'entreprise, dont
 * « Carburant » et « Entretien & Réparations ») sont verrouillées : ni renommage, ni suppression.
 *
 * @var App\Core\AuthUser $user
 * @var array<string, bool> $can
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array<int, int> $counts transactions par catégorie (toutes périodes, suppressions logiques incluses)
 */
$sel = static fn (string $name, string $value): string => ($filters[$name] ?? '') === $value ? ' selected' : '';
$pageUrl = static function (int $page) use ($filters): string {
    return '/finances/categories?' . http_build_query(array_merge($filters, ['page' => $page]));
};
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'finances', 'user' => $user], null) ?>

<h1>Catégories de transactions</h1>
<p><a href="/finances">Tableau de bord financier</a> | <a href="/finances/transactions">Transactions</a></p>

<?php if ($can['create']): ?>
    <h2>Créer une catégorie</h2>
    <form method="post" action="/finances/categories">
        <?= csrf_field() ?>
        <p>
            <label>Nom * <input type="text" name="name" required maxlength="100"></label>
            <label>Type *
                <select name="type" required>
                    <option value="expense">Dépense</option>
                    <option value="income">Recette</option>
                </select>
            </label>
            <button type="submit">Créer</button>
        </p>
    </form>
<?php endif; ?>

<form method="get" action="/finances/categories">
    <p>
        <label>Type
            <select name="type">
                <option value=""<?= $sel('type', '') ?>>Tous</option>
                <option value="income"<?= $sel('type', 'income') ?>>Recettes</option>
                <option value="expense"<?= $sel('type', 'expense') ?>>Dépenses</option>
            </select>
        </label>
        <label>Recherche <input type="text" name="q" maxlength="100" value="<?= e($filters['q']) ?>"></label>
        <button type="submit">Filtrer</button>
        <a href="/finances/categories">Réinitialiser</a>
    </p>
</form>

<div class="table-wrap"><table border="1">
    <thead><tr><th>Nom</th><th>Type</th><th>Origine</th><th>Transactions</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if ($result['items'] === []): ?>
        <tr><td colspan="5" class="empty">Aucune catégorie pour ces critères.</td></tr>
    <?php endif; ?>
    <?php foreach ($result['items'] as $c): ?>
        <?php $isSystem = (int) $c['is_system'] === 1; ?>
        <tr>
            <td><?= e($c['name']) ?></td>
            <td><span class="badge <?= $c['type'] === 'income' ? 'badge-success' : 'badge-danger' ?>"><?= $c['type'] === 'income' ? 'Recette' : 'Dépense' ?></span></td>
            <td><?= $isSystem ? '<span class="badge badge-system">Système</span>' : 'Libre' ?></td>
            <td class="num"><?= e((int) ($counts[(int) $c['id']] ?? 0)) ?></td>
            <td>
                <?php if ($isSystem): ?>
                    <small>Catégorie système : non modifiable</small>
                <?php else: ?>
                    <?php if ($can['edit']): ?><a href="/finances/categories/<?= e((int) $c['id']) ?>/modifier">Modifier</a><?php endif; ?>
                    <?php if ($can['delete']): ?>
                        <form method="post" action="/finances/categories/<?= e((int) $c['id']) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="_method" value="DELETE">
                            <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Confirmer</label>
                            <button type="submit">Supprimer</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>

<p>
    Page <?= e((int) $result['page']) ?> sur <?= e((int) $result['pages']) ?> — <?= e((int) $result['total']) ?> catégorie(s)
    <?php if ($result['page'] > 1): ?>| <a href="<?= e($pageUrl($result['page'] - 1)) ?>">Précédent</a><?php endif; ?>
    <?php if ($result['page'] < $result['pages']): ?>| <a href="<?= e($pageUrl($result['page'] + 1)) ?>">Suivant</a><?php endif; ?>
</p>
