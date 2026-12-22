<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $dep départ détaillé : route, bus, crew + start_local, end_local, actual_start, actual_end
 * @var array<string, string> $statusLabels
 * @var array<string, string> $errors
 * @var array<string, mixed> $old bus_id, primary_driver_id, relief (list<int>), service_date, departure_time, passengers_count
 * @var list<array<string, mixed>> $buses
 * @var list<array<string, mixed>> $drivers
 * @var bool $editable planifié ou affecté
 * @var array<string, bool> $can
 */
$err = static fn (string $key): string => isset($errors[$key]) ? '<br><span role="alert">' . e($errors[$key]) . '</span>' : '';
$status = (string) $dep['status'];
$id     = (int) $dep['id'];
$hasAssignment = $dep['bus_id'] !== null || $dep['crew'] !== [];
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'departures', 'user' => $user], null) ?>

<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Départ du ' . e($dep['start_local']) . ' 🚌',
    'icon' => '🚌',
    'content' => '',
], null) ?>

<?php if (isset($errors['_global'])): ?>
    <p role="alert"><strong>Erreur :</strong> <?= e($errors['_global']) ?></p>
<?php endif; ?>

<ul>
    <li>Statut : <strong><?= e($statusLabels[$status] ?? $status) ?></strong></li>
    <li>Ligne : <a href="/lignes/<?= e($dep['route']['id']) ?>"><?= e($dep['route']['code']) ?> — <?= e($dep['route']['name']) ?></a></li>
    <li>Départ prévu : <?= e($dep['start_local']) ?> — arrivée prévue : <?= e($dep['end_local']) ?> (heure locale)</li>
    <?php if ($dep['actual_start'] !== ''): ?><li>Départ réel : <?= e($dep['actual_start']) ?></li><?php endif; ?>
    <?php if ($dep['actual_end'] !== ''): ?><li>Arrivée réelle : <?= e($dep['actual_end']) ?></li><?php endif; ?>
    <?php if ($dep['passengers_count'] !== null): ?><li>Passagers : <?= e($dep['passengers_count']) ?></li><?php endif; ?>
    <li>Origine : <?= $dep['service_id'] !== null ? '<a href="/services/' . e($dep['service_id']) . '">service récurrent</a>' : 'départ ponctuel' ?></li>
    <?php if ($dep['notes'] !== null && $dep['notes'] !== ''): ?><li>Notes : <?= nl2br(e($dep['notes'])) ?></li><?php endif; ?>
</ul>

<h2>Affectation</h2>
<ul>
    <li>Bus :
        <?php if ($dep['bus'] === null): ?>
            <em>non affecté</em>
        <?php else: ?>
            <strong><?= e($dep['bus']['plate_number']) ?></strong>
            (<?= e(trim((string) $dep['bus']['brand'] . ' ' . (string) $dep['bus']['model'])) ?>, <?= e($dep['bus']['seats']) ?> places)
        <?php endif; ?>
    </li>
    <?php if ($dep['crew'] === []): ?>
        <li>Équipage : <em>aucun chauffeur affecté</em></li>
    <?php else: ?>
        <?php foreach ($dep['crew'] as $c): ?>
            <li><?= $c['duty'] === 'primary' ? 'Chauffeur principal' : 'Renfort' ?> :
                <strong><?= e($c['last_name']) ?> <?= e($c['first_name']) ?></strong><?= $c['phone'] !== null ? ' — ' . e($c['phone']) : '' ?></li>
        <?php endforeach; ?>
    <?php endif; ?>
</ul>

<p><a href="/departs">← Tous les départs</a></p>

<?php if ($can['assign'] && $editable): ?>
    <h2><?= $hasAssignment ? 'Modifier l\'affectation' : 'Affecter un bus et des chauffeurs' ?></h2>
    <?php if ($buses === [] || $drivers === []): ?>
        <p>Il faut au moins un bus et un chauffeur « en service » : <a href="/bus">bus</a> · <a href="/chauffeurs">chauffeurs</a>.</p>
    <?php else: ?>
        <p>L'affectation vérifie les chevauchements, les délais de rotation et de repos, les absences, les maintenances et la validité du permis.
           Si l'un de ces contrôles échoue, rien n'est modifié.</p>
        <form method="post" action="/departs/<?= e($id) ?>/affecter">
            <?= csrf_field() ?>
            <p>
                <label>Bus *
                    <select name="bus_id" required>
                        <option value="">— Choisir —</option>
                        <?php foreach ($buses as $b): ?>
                            <option value="<?= e($b['id']) ?>"<?= (string) $old['bus_id'] === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['plate_number']) ?> — <?= e(trim((string) $b['brand'] . ' ' . (string) $b['model'])) ?> (<?= e($b['seats']) ?> places)</option>
                        <?php endforeach; ?>
                    </select>
                </label><?= $err('bus_id') ?>
            </p>
            <p>
                <label>Chauffeur principal *
                    <select name="primary_driver_id" required>
                        <option value="">— Choisir —</option>
                        <?php foreach ($drivers as $d): ?>
                            <option value="<?= e($d['id']) ?>"<?= (string) $old['primary_driver_id'] === (string) $d['id'] ? ' selected' : '' ?>><?= e($d['last_name']) ?> <?= e($d['first_name']) ?> (permis <?= e($d['license_number']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label><?= $err('primary_driver_id') ?>
            </p>
            <fieldset>
                <legend>Chauffeurs de renfort (facultatif)</legend>
                <?php foreach ($drivers as $d): ?>
                    <label><input type="checkbox" name="relief_driver_ids[]" value="<?= e($d['id']) ?>"<?= in_array((int) $d['id'], $old['relief'], true) ? ' checked' : '' ?>> <?= e($d['last_name']) ?> <?= e($d['first_name']) ?></label><br>
                <?php endforeach; ?>
            </fieldset>
            <p><button type="submit"><?= $hasAssignment ? 'Enregistrer l\'affectation' : 'Affecter' ?></button></p>
        </form>
    <?php endif; ?>

    <?php if ($hasAssignment): ?>
        <form method="post" action="/departs/<?= e($id) ?>/desaffecter">
            <?= csrf_field() ?>
            <button type="submit">Désaffecter (retirer le bus et l'équipage)</button>
        </form>
    <?php endif; ?>
<?php endif; ?>

<?php if ($can['edit'] && $status === 'assigned'): ?>
    <h2>Démarrer</h2>
    <form method="post" action="/departs/<?= e($id) ?>/demarrer">
        <?= csrf_field() ?>
        <button type="submit">Démarrer le départ</button>
    </form>
<?php endif; ?>

<?php if ($can['edit'] && $status === 'in_progress'): ?>
    <h2>Terminer</h2>
    <form method="post" action="/departs/<?= e($id) ?>/terminer">
        <?= csrf_field() ?>
        <p>
            <label>Nombre de passagers (facultatif)
                <input type="number" name="passengers_count" min="0" max="65535" step="1" value="<?= e($old['passengers_count']) ?>">
            </label><?= $err('passengers_count') ?>
        </p>
        <button type="submit">Terminer le départ</button>
    </form>
<?php endif; ?>

<?php if ($can['edit'] && $editable): ?>
    <h2>Replanifier</h2>
    <form method="post" action="/departs/<?= e($id) ?>/replanifier">
        <?= csrf_field() ?>
        <p>
            <label>Date
                <input type="date" name="service_date" required value="<?= e($old['service_date']) ?>">
            </label><?= $err('service_date') ?>
        </p>
        <p>
            <label>Heure de départ (heure locale)
                <input type="time" name="departure_time" required value="<?= e($old['departure_time']) ?>">
            </label><?= $err('departure_time') ?>
        </p>
        <button type="submit">Replanifier</button>
    </form>

    <h2>Annuler le départ</h2>
    <form method="post" action="/departs/<?= e($id) ?>/annuler">
        <?= csrf_field() ?>
        <p>
            <label>Motif (facultatif)
                <input type="text" name="reason" maxlength="200">
            </label>
        </p>
        <button type="submit">Annuler ce départ</button>
    </form>
<?php endif; ?>

<?php if ($can['delete'] && in_array($status, ['planned', 'cancelled'], true)): ?>
    <h2>Supprimer le départ</h2>
    <form method="post" action="/departs/<?= e($id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="DELETE">
        <label><input type="checkbox" name="confirm" value="1" required> Je confirme la suppression de ce départ</label>
        <button type="submit">Supprimer</button>
    </form>
<?php endif; ?>
