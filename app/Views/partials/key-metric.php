<?php
/**
 * Carte récapitulative / chiffre clé réutilisable (ds-metric).
 *
 * @var string $label Libellé
 * @var string $value Valeur à afficher (en gros)
 * @var string|null $icon Icône ou emoji
 * @var string|null $subtext Texte secondaire en dessous de la valeur
 */
$label = $label ?? '';
$value = $value ?? '';
$icon = $icon ?? null;
$subtext = $subtext ?? null;
?>
<div class="ds-metric">
    <?php if ($icon): ?>
        <div class="ds-metric-icon"><?= e($icon) ?></div>
    <?php endif; ?>
    <div>
        <div class="ds-metric-value"><?= e($value) ?></div>
        <div class="ds-metric-label"><?= e($label) ?></div>
        <?php if ($subtext): ?>
            <div class="ds-text-muted ds-text-sm"><?= e($subtext) ?></div>
        <?php endif; ?>
    </div>
</div>