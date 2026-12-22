<?php
/**
 * Champ de saisie avec icône de guidage (ds-input).
 *
 * @var string $name Nom du champ
 * @var string $type Type (text, email, password, number, etc.)
 * @var string|null $label Libellé du champ
 * @var string|null $icon Icône ou emoji à gauche
 * @var string|null $placeholder Texte d'indice
 * @var string|null $value Valeur par défaut
 * @var bool $required Champ obligatoire
 * @var array $errors Erreurs de validation (clé = nom du champ)
 * @var array $attrs Attributs HTML additionnels
 */
$name = $name ?? '';
$type = $type ?? 'text';
$label = $label ?? null;
$icon = $icon ?? null;
$placeholder = $placeholder ?? null;
$value = $value ?? '';
$required = $required ?? false;
$errors = $errors ?? [];
$attrs = $attrs ?? [];

$fieldError = $errors[$name] ?? null;
$id = 'input_' . $name;
$hasError = $fieldError !== null;
$requiredAttr = $required ? ' required' : '';
$attrStr = '';
foreach ($attrs as $k => $v) {
    $attrStr .= ' ' . $k . '="' . e($v) . '"';
}
?>
<?php if ($label): ?>
    <label for="<?= e($id) ?>" class="ds-label"><?= e($label) ?></label>
<?php endif; ?>
<div class="ds-input-group">
    <?php if ($icon): ?>
        <span class="ds-input-icon"><?= e($icon) ?></span>
    <?php endif; ?>
    <input
        type="<?= e($type) ?>"
        name="<?= e($name) ?>"
        id="<?= e($id) ?>"
        value="<?= e($value) ?>"
        placeholder="<?= e($placeholder) ?>"
        class="ds-input<?= $hasError ? ' ds-input-error' : '' ?>"
        <?= $requiredAttr ?>
        <?= $attrStr ?>
    />
</div>
<?php if ($hasError): ?>
    <span class="field-error"><?= e($fieldError) ?></span>
<?php endif; ?>