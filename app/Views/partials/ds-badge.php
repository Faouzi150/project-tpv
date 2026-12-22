<?php
/**
 * Badge d'état réutilisable (ds-badge).
 *
 * @var string $label Texte du badge
 * @var string $variant Variante : success | warning | danger | info | neutral
 * @var string|null $icon Emoji ou icône à gauche du texte
 */
$label = $label ?? '';
$variant = $variant ?? 'neutral';
$icon = $icon ?? null;
?>
<span class="ds-badge ds-badge-<?= e($variant) ?>">
    <?php if ($icon): ?><?= e($icon) ?> <?php endif; ?>
    <?= e($label) ?>
</span>