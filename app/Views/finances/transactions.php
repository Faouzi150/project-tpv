<?php
/**
 * Liste des transactions (manuelles et automatiques) avec filtres.
 * Les transactions automatiques (pleins / maintenances) sont en lecture seule ici :
 * on modifie la source, la transaction est resynchronisée (Lot 7, Partie 1).
 *
 * @var App\Core\AuthUser $user
 * @var array<string, bool> $can
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, mixed> $summary
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $routes
 */
use App\Repositories\FinanceRepository;

$fmtDate = static function (mixed $d): string {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $d);
    return $dt !== false ? $dt->format('d/m/Y') : (string) $d;
};
$pageUrl = static function (int $page) use ($filters): string {
    return '/finances/transactions?' . http_build_query(array_merge($filters, ['page' => $page]));
};
$sel = static fn (string $name, string $value): string => ($filters[$name] ?? '') === $value ? ' selected' : '';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'finances', 'user' => $user], null) ?>

<h1>Transactions</h1>
<p><a href="/finances">Tableau de bord financier</a> | <a href="/finances/categories">Catégories</a></p>

<p>Sur la période affichée : recettes <strong><?= e(FinanceRepository::formatDzd((float) $summary['income'])) ?></strong>
(<?= e((int) $summary['income_count']) ?>), dépenses <strong><?= e(FinanceRepository::formatDzd((float) $summary['expense'])) ?></strong>
(<?= e((int) $summary['expense_count']) ?>), résultat net <strong><?= e(FinanceRepository::formatDzd((float) $summary['net'])) ?></strong>.</p>

<form method="get" action="/finances/transactions">
    <p>
        <label>Type
            <select name="type">
                <option value=""<?= $sel('type', '') ?>>Tous</option>
                <option value="income"<?= $sel('type', 'income') ?>>Recettes</option>
                <option value="expense"<?= $sel('type', 'expense') ?>>Dépenses</option>
            </select>
        </label>
        <label>Catégorie
            <select name="category_id">
                <option value="">Toutes</option>
                <?php foreach (['income' => 'Recettes', 'expense' => 'Dépenses'] as $t => $label): ?>
                    <optgroup label="<?= e($label) ?>">
                    <?php foreach ($categories as $c): if ($c['type'] !== $t) continue; ?>
                        <option value="<?= e($c['id']) ?>"<?= $sel('category_id', (string) $c['id']) ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Bus
            <select name="bus_id">
                <option value="">Tous</option>
                <?php foreach ($buses as $b): ?>
                    <option value="<?= e($b['id']) ?>"<?= $sel('bus_id', (string) $b['id']) ?>><?= e($b['plate_number']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Ligne
            <select name="route_id">
                <option value="">Toutes</option>
                <?php foreach ($routes as $r): ?>
                    <option value="<?= e($r['id']) ?>"<?= $sel('route_id', (string) $r['id']) ?>><?= e($r['code']) ?> — <?= e($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </p>
    <p>
        <label>Du <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
        <label>Au <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
        <label>Recherche <input type="text" name="q" maxlength="100" value="<?= e($filters['q']) ?>" placeholder="Description, référence, plaque…"></label>
        <button type="submit">Filtrer</button>
        <a href="/finances/transactions">Réinitialiser</a>
    </p>
</form>

<?php if ($can['create']): ?>
    <p><a href="/finances/transactions/nouvelle">Nouvelle transaction</a></p>
<?php endif; ?>

<div class="table-wrap"><table border="1">
    <thead>
        <tr><th>Date</th><th>Catégorie</th><th>Description / référence</th><th>Bus</th><th>Ligne</th><th>Paiement</th><th>Montant</th><th>Origine</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php if ($result['items'] === []): ?>
        <tr><td colspan="9" class="empty">Aucune transaction pour ces critères.</td></tr>
    <?php endif; ?>
    <?php foreach ($result['items'] as $t): ?>
        <tr>
            <td><?= e($fmtDate($t['transaction_date'])) ?></td>
            <td><?= e($t['category_name']) ?> <span class="badge <?= $t['type'] === 'income' ? 'badge-success' : 'badge-danger' ?>"><?= $t['type'] === 'income' ? 'Recette' : 'Dépense' ?></span></td>
            <td>
                <?= e($t['description'] ?? '') ?>
                <?php if (!empty($t['reference'])): ?><br><small>Réf. <?= e($t['reference']) ?></small><?php endif; ?>
            </td>
            <td><?= e($t['plate_number'] ?? '—') ?></td>
            <td><?= $t['route_code'] !== null ? e($t['route_code']) . ' — ' . e($t['route_name']) : '—' ?></td>
            <td><?= e($t['payment_name']) ?></td>
            <td class="num"><?= ($t['type'] === 'income' ? '+' : '-') . e(FinanceRepository::formatDzd((float) $t['amount'])) ?></td>
            <td>
                <?php if ($t['auto_source'] === 'fuel'): ?><span class="badge badge-auto">Auto — plein</span>
                <?php elseif ($t['auto_source'] === 'maintenance'): ?><span class="badge badge-auto">Auto — maintenance</span>
                <?php else: ?><span class="badge badge-neutral">Manuelle</span><?php endif; ?>
            </td>
            <td>
                <?php if ($t['auto_source'] === null): ?>
                    <?php if ($can['edit']): ?><a href="/finances/transactions/<?= e((int) $t['id']) ?>/modifier">Modifier</a><?php endif; ?>
                    <?php if ($can['delete']): ?>
                        <form method="post" action="/finances/transactions/<?= e((int) $t['id']) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="_method" value="DELETE">
                            <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Confirmer</label>
                            <button type="submit">Supprimer</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <small>Modifiable via le <?= $t['auto_source'] === 'fuel' ? 'plein' : 'l\'intervention de maintenance' ?> d'origine</small>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>

<p>
    Page <?= e((int) $result['page']) ?> sur <?= e((int) $result['pages']) ?> — <?= e((int) $result['total']) ?> transaction(s)
    <?php if ($result['page'] > 1): ?>| <a href="<?= e($pageUrl($result['page'] - 1)) ?>">Précédent</a><?php endif; ?>
    <?php if ($result['page'] < $result['pages']): ?>| <a href="<?= e($pageUrl($result['page'] + 1)) ?>">Suivant</a><?php endif; ?>
</p>
