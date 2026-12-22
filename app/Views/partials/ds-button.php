<?php
/**
 * Bouton du Design System réutilisable.
 *
 * @var string $label Libellé du bouton
 * @var string $variant Variante : primary | secondary | danger
 * @var string|null $icon Icône ou emoji à gauche du libellé
 * @var string $size Taille : default | sm
 * @var bool $block Bouton pleine largeur
 * @var array $attrs Attributs HTML additionnels (type, name, etc.)
 * @var string|null $href Si défini, rend un <a> au lieu d'un <button>
 */
$label = $label ?? '';
$variant = $variant ?? 'primary';
$icon = $icon ?? null;
$size = $size ?? 'default';
$block = $block ?? false;
$attrs = $attrs ?? [];
$href = $href ?? null;

$variantClass = match ($variant) {
    'secondary' => 'ds-btn-secondary',
    'danger'    => 'ds-btn-danger',
    default     => 'ds-btn-primary',
};
$sizeClass = $size === 'sm' ? 'ds-btn-sm' : '';
$blockClass = $block ? 'ds-btn-block' : '';
$tag = $href ? 'a' : 'button';
$tagAttrs = $href ? 'href="' . e($href) . '"' : '';
foreach ($attrs as $k => $v) {
    $tagAttrs .= ' ' . $k . '="' . e($v) . '"';
}
?>
<<?= $tag ?> class="ds-btn <?= $variantClass ?> <?= $sizeClass ?> <?= $blockClass ?>" <?= $tagAttrs ?>>
    <?php if ($icon): ?>
        <span class="ds-btn-icon"><?= e($icon) ?></span>
    <?php endif; ?>
    <?= e($label) ?>
</<?= $tag ?>>