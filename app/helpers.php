<?php

declare(strict_types=1);

use App\Core\Csrf;

/** Échappe une valeur pour l'afficher dans du HTML (contenu et attributs). À utiliser pour TOUTE donnée affichée. */
function e(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if (!is_scalar($value) && !$value instanceof Stringable) {
        throw new InvalidArgumentException('e() attend une valeur affichable (texte, nombre).');
    }
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Champ caché contenant le jeton CSRF, à placer dans chaque formulaire POST. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Csrf::token()) . '">';
}
