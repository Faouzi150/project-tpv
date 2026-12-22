<?php
/**
 * Carte verre (ds-card) réutilisable.
 *
 * @var string|null $title Titre de la carte
 * @var string|null $subtitle Sous-titre
 * @var string|null $icon Icône ou emoji à afficher à côté du titre
 * @var string $class Classes CSS additionnelles
 * @var string $content HTML déjà produit (de confiance)
 */
$title = $title ?? null;
$subtitle = $subtitle ?? null;
$icon = $icon ?? null;
$class = $class ?? '';
$content = $content ?? '';
?>
<div class="ds-card <?= e($class) ?>">
    <?php if ($title || $icon): ?>
        <div class="ds-card-header">
            <?php if ($icon): ?>
                <span class="ds-card-icon"><?= e($icon) ?></span>
            <?php endif; ?>
            <?php if ($title): ?>
                <h3 class="ds-card-title"><?= e($title) ?></h3>
            <?php endif; ?>
            <?php if ($subtitle): ?>
                <p class="ds-card-subtitle"><?= e($subtitle) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="ds-card-body">
        <?= $content ?>
    </div>
</div>