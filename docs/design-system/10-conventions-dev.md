# 10 — Conventions de développement frontend

## 📁 Organisation des fichiers

```
public/assets/css/
├── saas-tokens.css        # Existante, conservée (conforme CSP)
└── design-system.css      # Nouveau : tokens Glassmorphism + composants

public/assets/icons/
├── bus.svg, driver.svg, stop.svg, ...
└── (24x24, currentColor, pas de script)

app/Views/layouts/
├── app.php                # Mise à jour : lien CSS design-system + fond dégradé

app/Views/partials/
├── fleet_nav.php          # Existante, conservée
├── glass-card.php         # Nouveau : carte verre réutilisable
├── ds-button.php          # Nouveau : bouton design system
├── ds-input.php           # Nouveau : champ de saisie
├── ds-badge.php           # Nouveau : badge d'état
├── ds-flash.php           # Nouveau : alerte flash
├── empty-state.php        # Nouveau : état vide
└── key-metric.php         # Nouveau : carte chiffre clé
```

---

## 🎨 Préfixe des classes CSS

Toutes les classes du Design System utilisent le préfixe **`ds-`** :

- `.ds-card`, `.ds-btn`, `.ds-input`, `.ds-badge`, `.ds-flash`, `.ds-empty`, `.ds-metric`, `.ds-nav`, `.ds-table`, `.ds-section`

Les classes existantes de `saas-tokens.css` (`.badge`, `.num`, `.table-wrap`, etc.) sont conservées pour la rétrocompatibilité.

---

## ⚠️ Règle CSP (Content Security Policy)

L'application applique une CSP stricte. Il est **interdit** :

- ❌ `style="..."` sur n'importe quel élément
- ❌ `<script>...</script>` en ligne
- ❌ `onclick="..."`, `onchange="..."`, `onsubmit="..."`, etc.
- ❌ `javascript:` dans les liens

Il est **obligatoire** :

- ✅ Tout le CSS dans `public/assets/css/design-system.css` (ou `saas-tokens.css`)
- ✅ Tout JavaScript dans un fichier externe séparé
- ✅ Les classes CSS pour le style, pas d'attributs de style

---

## 🐘 Structure d'une vue PHP

```php
<?php
/**
 * @var App\Core\AuthUser $user
 * @var array<string, mixed> $data
 */
?>
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'bus', 'user' => $user], null) ?>

<section class="ds-section">
    <div class="ds-section-header">
        <span class="ds-section-icon">🚌</span>
        <h2 class="ds-section-title">Mes bus</h2>
    </div>
    <div class="ds-section-body">
        <!-- Contenu avec composants ds-* -->
    </div>
</section>
```

### Règles pour les vues

1. **Toujours commencer par le partial de navigation** si c'est une page de l'espace entreprise.
2. **Utiliser `e()` pour échapper toutes les variables affichées** (protection XSS).
3. **Utiliser `csrf_field()` dans tous les formulaires POST**.
4. **Aucun style inline**, aucune classe JavaScript en ligne.
5. **Les flashs** sont gérés automatiquement par le layout `app.php`.

---

## 🔗 Intégration d'une icône SVG

```html
<!-- Icône décorative (texte à côté) -->
<img src="/assets/icons/bus.svg" alt="" width="20" height="20" class="ds-icon">

<!-- Icône fonctionnelle (sans texte) -->
<button class="ds-btn ds-btn-icon" aria-label="Supprimer">
    <img src="/assets/icons/delete.svg" alt="Supprimer" width="20" height="20">
</button>
```

---

## 📋 Checkliste avant de committer une vue

- [ ] Lien CSS `design-system.css` présent dans le layout
- [ ] Pas de `style="..."` nulle part
- [ ] Pas de `<script>` en ligne
- [ ] Pas d'événements JS en ligne (`onclick`, etc.)
- [ ] Toutes les variables échappées avec `e()`
- [ ] CSRF présent sur les formulaires POST
- [ ] Icônes SVG avec `alt` approprié
- [ ] Cibles tactiles ≥ 44px
- [ ] Respect des tokens `ds-*` (pas de valeurs en dur)
- [ ] État vide prévu si aucune donnée
- [ ] Texte simple, pas de jargon

---

## 📄 Fichiers associés

- `02-tokens.md` — variables CSS à utiliser
- `04-composants.md` — classes et composants disponibles
- `public/assets/css/design-system.css` — implémentation
- `skill-frontend-php-css.md` — compétence Cline pour développer selon ces conventions