<?php
/**
 * État vide réutilisable (ds-empty).
 *
 * @var string $icon Icône ou emoji
 * @var string $title Titre
 * @var string|null $subtitle Sous-titre
 * @var array $action Bouton d'action (label, href, variant, icon)
 */
$icon = $icon ?? '📭';
$title = $title ?? 'Aucune donnée';
$subtitle = $subtitle ?? null;
$action = $action ?? null;
?>
<div class="ds-empty">
    <div class="ds-empty-icon"><?= e($icon) ?></div>
    <h3><?= e($title) ?></h3>
    <?php if ($subtitle): ?>
        <p><?= e($subtitle) ?></p>
    <?php endif; ?>
    <?php if ($action): ?>
        <?= \App\Core\View::render('partials/ds-button', $action, null) ?>
    <?php endif; ?>
</div>