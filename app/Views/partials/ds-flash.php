<?php
/**
 * Alerte flash réutilisable (ds-flash).
 *
 * @var string $type Type : success | error | warning | info
 * @var string $message Message à afficher
 * @var string|null $icon Emoji ou icône à gauche
 */
$type = $type ?? 'info';
$message = $message ?? '';
$icon = $icon ?? null;
?>
<div class="ds-flash ds-flash-<?= e($type) ?>" role="status">
    <?php if ($icon): ?>
        <span class="ds-flash-icon"><?= e($icon) ?></span>
    <?php endif; ?>
    <?= e($message) ?>
</div>