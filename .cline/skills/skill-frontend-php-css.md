# Skill : Frontend PHP & CSS (project-tpv)

## Objectif
Développer une vue PHP du projet en respectant l'architecture MVC existante, la CSP stricte, les tokens du Design System et les conventions de nommage.

## Quand l'utiliser
- Création ou refonte d'une vue dans `app/Views/`.
- Modification du layout `app/Views/layouts/app.php`.
- Création d'un partial dans `app/Views/partials/`.

## Étapes

1. **Vérifier le layout** : `app/Views/layouts/app.php` doit lier `design-system.css` (en plus de `saas-tokens.css`).
2. **Rendre le partial de navigation** en début de vue (espace entreprise) :
   ```php
   <?= \App\Core\View::render('partials/fleet_nav', ['active' => 'cle', 'user' => $user], null) ?>
   ```
3. **Utiliser les classes `ds-*`** pour le style (jamais de style inline).
4. **Échapper toutes les variables** avec `e()`.
5. **Inclure `csrf_field()`** dans tous les formulaires POST.
6. **Aucun script inline**, aucun gestionnaire d'événement en ligne.
7. **Respecter la structure** : sections avec `.ds-section`, cartes avec `.ds-card`, boutons avec `.ds-btn`.

## Exemple de vue PHP complète

```php
<?php
/**
 * @var App\Core\AuthUser $user
 */
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'bus', 'user' => $user], null) ?>

<section class="ds-section">
    <div class="ds-section-header">
        <span class="ds-section-icon">🚌</span>
        <h2 class="ds-section-title">Mes bus</h2>
    </div>
    <div class="ds-section-body">
        <button class="ds-btn ds-btn-primary">+ Ajouter un bus 🚌</button>
    </div>
</section>
```

## Règles CSP (obligatoire)

| Interdit | Autorisé |
|----------|----------|
| `style="..."` | Classes CSS externes (`ds-*`, `badge`, `num`, etc.) |
| `<script>...</script>` | Fichier JS externe séparé |
| `onclick="..."` | Écouteurs JS dans fichier externe |
| `javascript:` dans href | Lien classique vers une route |

## Fichiers de référence
- `docs/design-system/10-conventions-dev.md`
- `docs/design-system/02-tokens.md`
- `public/assets/css/saas-tokens.css` (existante, conservée)
- `public/assets/css/design-system.css` (nouvelle)