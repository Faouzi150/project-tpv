<?php
/**
 * @var App\Core\AuthUser $user
 * @var array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int} $result
 * @var array<string, string> $filters
 * @var array<string, string> $targetLabels
 * @var array<string, string> $docTypes
 * @var array<string, bool> $can
 */
$pageUrl = static fn (array $f, int $page): string => '/documents?' . http_build_query(array_filter($f + ['page' => $page], static fn ($v) => $v !== ''));
$hasFilter = implode('', $filters) !== '';
$size = static fn (int $b): string => $b >= 1048576 ? number_format($b / 1048576, 1, ',', ' ') . ' Mo' : number_format($b / 1024, 0, ',', ' ') . ' Ko';
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'documents', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Documents 📄',
    'icon' => '📄',
    'content' =>
    ($can['create'] ? \App\Core\View::render('partials/ds-button', [
        'label' => '+ Envoyer un document',
        'href' => '/documents/nouveau',
        'variant' => 'primary',
        'icon' => '➕',
    ]) : ''),
], null) ?>

<form method="get" action="/documents">
    <label>Nom du fichier
        <input type="search" name="q" value="<?= e($filters['q']) ?>">
    </label>
    <label>Rattaché à
        <select name="target_type">
            <option value="">Tout</option>
            <?php foreach ($targetLabels as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['target_type'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Type
        <select name="doc_type">
            <option value="">Tous</option>
            <?php foreach ($docTypes as $code => $label): ?>
                <option value="<?= e($code) ?>"<?= $filters['doc_type'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($hasFilter): ?><a href="/documents">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($result['items'] === []): ?>
    <p class="empty"><em>Aucun document<?= $hasFilter ? ' ne correspond à ces critères' : ' enregistré pour le moment' ?>.</em></p>
<?php else: ?>
    <p><?= e($result['total']) ?> document(s).</p>
    <div class="table-wrap">
    <div class="ds-table-wrap"><table class="ds-table">
        <thead><tr><th>Nom</th><th>Type</th><th>Rattaché à</th><th>Taille</th><th>Actions</th></tr></thead>
        <tbody>
            <?php foreach ($result['items'] as $d): ?>
                <tr>
                    <td><strong><a href="/documents/<?= e($d['id']) ?>"><?= e($d['original_name']) ?></a></strong></td>
                    <td><span class="badge badge-neutral"><?= e($docTypes[$d['doc_type']] ?? $d['doc_type']) ?></span></td>
                    <td><?= e($d['target_label']) ?></td>
                    <td class="num"><?= e($size((int) $d['size_bytes'])) ?></td>
                    <td><a href="/documents/<?= e($d['id']) ?>/telecharger">Télécharger</a></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($result['pages'] > 1): ?>
        <nav aria-label="Pagination"><p>Page <?= e($result['page']) ?> sur <?= e($result['pages']) ?>
            <?php if ($result['page'] > 1): ?>| <a href="<?= e($pageUrl($filters, $result['page'] - 1)) ?>">Précédent</a><?php endif; ?>
            <?php if ($result['page'] < $result['pages']): ?>| <a href="<?= e($pageUrl($filters, $result['page'] + 1)) ?>">Suivant</a><?php endif; ?></p></nav>
    <?php endif; ?>
<?php endif; ?>
