<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $doc document (target_label, uploader, created_local)
 * @var array<string, string> $docTypes
 * @var bool $isImage
 * @var array<string, bool> $can
 */
$id = (int) $doc['id'];
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'documents', 'user' => $user], null) ?>

<h1>Document — <?= e($doc['original_name']) ?></h1>

<ul>
    <li>Type : <span class="badge badge-neutral"><?= e($docTypes[$doc['doc_type']] ?? $doc['doc_type']) ?></span></li>
    <li>Rattaché à : <?= e($doc['target_label']) ?></li>
    <li>Format détecté : <?= e($doc['mime_type']) ?> — taille : <?= e(number_format((int) $doc['size_bytes'], 0, ',', ' ')) ?> octets</li>
    <li>Envoyé le <?= e($doc['created_local']) ?><?= $doc['uploader'] !== '' ? ' par ' . e($doc['uploader']) : '' ?></li>
    <li>Empreinte SHA-256 : <code><?= e($doc['sha256']) ?></code></li>
</ul>

<p>
    <a href="/documents">← Tous les documents</a>
    | <a href="/documents/<?= e($id) ?>/telecharger">Télécharger</a>
    <?php if ($isImage): ?>| <a href="/documents/<?= e($id) ?>/voir">Afficher l'image</a><?php endif; ?>
</p>

<form method="post" action="/documents/<?= e($id) ?>/verifier">
    <?= csrf_field() ?>
    <button type="submit">Vérifier l'intégrité du fichier</button>
</form>

<?php if ($can['delete']): ?>
    <h2>Supprimer</h2>
    <p>Le document disparaît des listes ; le fichier est conservé sur le serveur.</p>
    <form method="post" action="/documents/<?= e($id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce document</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
