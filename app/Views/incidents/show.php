<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $inc incident (when_local, resolved_local)
 * @var array<string, mixed>|null $bus
 * @var array<string, mixed>|null $driver
 * @var array<string, mixed>|null $departure
 * @var array<string, string> $typeLabels
 * @var array<string, string> $severityLabels
 * @var array<string, string> $statusLabels
 * @var array<string, string> $errors
 * @var array<string, string> $old status, resolution
 * @var list<array<string, mixed>> $documents
 * @var array<string, bool> $can
 */
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
$id = (int) $inc['id'];
$next = ['open' => ['in_progress' => 'En cours', 'resolved' => 'Résolu'], 'in_progress' => ['resolved' => 'Résolu'], 'resolved' => ['closed' => 'Clos', 'in_progress' => 'Rouvrir (en cours)'], 'closed' => []][$inc['status']] ?? [];
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'incidents', 'user' => $user], null) ?>

<h1>Incident — <?= e($typeLabels[$inc['type']] ?? $inc['type']) ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<ul>
    <li>Statut : <strong><?= e($statusLabels[$inc['status']] ?? $inc['status']) ?></strong> — gravité : <strong><?= e($severityLabels[$inc['severity']] ?? $inc['severity']) ?></strong></li>
    <li>Survenu le : <?= e($inc['when_local']) ?> (heure locale)</li>
    <?php if ($bus !== null): ?><li>Bus : <strong><?= e($bus['plate_number']) ?></strong></li><?php endif; ?>
    <?php if ($driver !== null): ?><li>Chauffeur : <strong><?= e($driver['last_name']) ?> <?= e($driver['first_name']) ?></strong></li><?php endif; ?>
    <?php if ($departure !== null && $user->can('departures.view')): ?><li>Départ : <a href="/departs/<?= e($departure['id']) ?>">voir le départ</a></li><?php endif; ?>
    <li>Description : <?= nl2br(e($inc['description'])) ?></li>
    <?php if ($inc['resolution'] !== null): ?><li>Résolution : <?= nl2br(e($inc['resolution'])) ?><?= $inc['resolved_local'] !== '' ? ' (le ' . e($inc['resolved_local']) . ')' : '' ?></li><?php endif; ?>
</ul>

<p>
    <a href="/incidents">← Incidents</a>
    <?php if ($can['edit'] && $inc['status'] !== 'closed'): ?>| <a href="/incidents/<?= e($id) ?>/modifier">Modifier</a><?php endif; ?>
</p>

<?php if ($can['edit'] && $next !== []): ?>
    <h2>Faire avancer l'incident</h2>
    <form method="post" action="/incidents/<?= e($id) ?>/statut">
        <?= csrf_field() ?>
        <p><label>Nouveau statut *
            <select name="status" required>
                <?php foreach ($next as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $old['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label><?= $err('status') ?></p>
        <p><label>Résolution (obligatoire pour « Résolu »)
            <textarea name="resolution" maxlength="5000" rows="4" cols="60"><?= e($old['resolution']) ?></textarea></label><?= $err('resolution') ?></p>
        <button type="submit">Enregistrer</button>
    </form>
<?php endif; ?>

<h2>Documents</h2>
<?php if ($documents === []): ?><p><em>Aucun document rattaché.</em></p><?php else: ?>
    <ul><?php foreach ($documents as $d): ?>
        <li><a href="/documents/<?= e($d['id']) ?>"><?= e($d['original_name']) ?></a></li>
    <?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($can['upload']): ?><p><a href="/documents/nouveau?target_type=incident&amp;target_id=<?= e($id) ?>">+ Joindre un document (constat, photo…)</a></p><?php endif; ?>

<?php if ($can['delete']): ?>
    <h2>Supprimer</h2>
    <form method="post" action="/incidents/<?= e($id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cet incident</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
