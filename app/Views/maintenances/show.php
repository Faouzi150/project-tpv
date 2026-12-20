<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $m maintenance (start_local, end_local)
 * @var array<string, mixed>|null $bus
 * @var array<string, string> $typeLabels
 * @var array<string, string> $statusLabels
 * @var array<string, string> $errors
 * @var array<string, string> $old ends_at, cost, mileage_km
 * @var list<array<string, mixed>> $documents
 * @var array<string, bool> $can
 */
$err = static fn (string $k): string => isset($errors[$k]) ? '<br><span role="alert">' . e($errors[$k]) . '</span>' : '';
$id = (int) $m['id'];
$open = in_array($m['status'], ['planned', 'in_progress'], true);
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'maintenance', 'user' => $user], null) ?>

<h1>Maintenance <?= $m['maintenance_type'] === 'preventive' ? 'préventive' : 'corrective' ?> — <?= e($bus['plate_number'] ?? '') ?></h1>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<ul>
    <li>Statut : <strong><?= e($statusLabels[$m['status']] ?? $m['status']) ?></strong></li>
    <li>Début : <?= e($m['start_local']) ?> — fin : <?= $m['end_local'] !== '' ? e($m['end_local']) : '<em>sans date de fin</em>' ?> (heure locale)</li>
    <li>Bloque le bus : <strong><?= (int) $m['blocks_bus'] === 1 ? 'oui' : 'non' ?></strong></li>
    <?php if ($m['description'] !== null): ?><li>Description : <?= e($m['description']) ?></li><?php endif; ?>
    <?php if ($m['supplier'] !== null): ?><li>Fournisseur : <?= e($m['supplier']) ?></li><?php endif; ?>
    <li>Coût : <?= e(number_format((float) $m['cost'], 2, ',', ' ')) ?> DZD</li>
    <li>Kilométrage : <?= $m['mileage_km'] !== null ? e(number_format((int) $m['mileage_km'], 0, ',', ' ')) . ' km' : '<em>non renseigné</em>' ?>
        <?php if ($bus !== null): ?>(compteur actuel du bus : <?= e(number_format((int) $bus['mileage_km'], 0, ',', ' ')) ?> km)<?php endif; ?></li>
</ul>

<p>
    <a href="/maintenances">← Toutes les maintenances</a>
    <?php if ($can['edit'] && $open): ?>| <a href="/maintenances/<?= e($id) ?>/modifier">Modifier</a><?php endif; ?>
</p>

<?php if ($can['edit'] && $m['status'] === 'planned'): ?>
    <form method="post" action="/maintenances/<?= e($id) ?>/demarrer">
        <?= csrf_field() ?>
        <button type="submit">Démarrer la maintenance</button>
    </form>
<?php endif; ?>

<?php if ($can['edit'] && $open): ?>
    <h2>Terminer la maintenance</h2>
    <form method="post" action="/maintenances/<?= e($id) ?>/terminer">
        <?= csrf_field() ?>
        <p><label>Fin (heure locale)
            <input type="datetime-local" name="ends_at" value="<?= e($old['ends_at'] ?? '') ?>"></label><?= $err('ends_at') ?></p>
        <p><label>Coût final (DZD)
            <input type="number" name="cost" min="0" step="0.01" value="<?= e($old['cost'] ?? '') ?>"></label><?= $err('cost') ?></p>
        <p><label>Kilométrage du bus à la fin<?= $m['maintenance_type'] === 'preventive' ? ' (obligatoire : référence de la prochaine vidange)' : '' ?>
            <input type="number" name="mileage_km" min="0" step="1" value="<?= e($old['mileage_km'] ?? '') ?>"></label><?= $err('mileage_km') ?></p>
        <button type="submit">Terminer</button>
    </form>

    <h2>Annuler la maintenance</h2>
    <form method="post" action="/maintenances/<?= e($id) ?>/annuler">
        <?= csrf_field() ?>
        <button type="submit">Annuler cette maintenance (le bus redevient disponible)</button>
    </form>
<?php endif; ?>

<h2>Documents</h2>
<?php if ($documents === []): ?><p><em>Aucun document rattaché.</em></p><?php else: ?>
    <ul><?php foreach ($documents as $d): ?>
        <li><a href="/documents/<?= e($d['id']) ?>"><?= e($d['original_name']) ?></a></li>
    <?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($can['upload']): ?><p><a href="/documents/nouveau?target_type=maintenance&amp;target_id=<?= e($id) ?>">+ Joindre un document (facture, rapport…)</a></p><?php endif; ?>

<?php if ($can['delete'] && in_array($m['status'], ['planned', 'cancelled'], true)): ?>
    <h2>Supprimer</h2>
    <form method="post" action="/maintenances/<?= e($id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de cette maintenance</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
