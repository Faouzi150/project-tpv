# Skill : Appliquer le Design System sur une page

## Objectif
Appliquer le Design System complet (Glassmorphism, UX débutant, composants, icônes, animations, responsive) sur une page donnée du projet.

## Quand l'utiliser
- Refonte d'une vue existante vers le nouveau design.
- Création d'une nouvelle page (nouvelle route).
- Mise à jour d'un layout ou d'un partial partagé.

## Étapes

### 1. Analyser la route
Consulter `docs/design-system/09-guide-pages.md` pour connaître :
- Le titre de la page et son icône principale.
- L'action principale unique.
- Les composants à utiliser.
- Les états à gérer (vide, succès, erreur).

### 2. Préparer le layout
Vérifier que `app/Views/layouts/app.php` inclut :
- `saas-tokens.css` (existante)
- `design-system.css` (nouvelle)

### 3. Rendre la navigation
Pour une page de l'espace entreprise, inclure en début de vue :
```php
<?= \App\Core\View::render('partials/fleet_nav', ['active' => 'cle-de-la-route', 'user' => $user], null) ?>
```

### 4. Structurer le contenu
Utiliser les composants du Design System :
- `.ds-section` pour chaque section
- `.ds-card` pour regrouper du contenu
- `.ds-btn` pour les actions (une seule primaire par écran)
- `.ds-badge` pour les états
- `.ds-flash` pour les retours utilisateur
- `.ds-empty` quand aucune donnée

### 5. Ajouter les icônes et emojis
- Icône SVG depuis `public/assets/icons/`
- Emoji de fallback depuis `docs/design-system/05-icones-emojis.md`

### 6. Vérifier le responsive
- Tester sur mobile (< 760px)
- Cibles tactiles ≥ 44px
- Formulaires pleine largeur sur mobile

### 7. Valider la CSP et l'accessibilité
- Aucun style inline
- Aucun script inline
- Variables échappées avec `e()`
- CSRF sur les formulaires POST
- Labels associés aux champs
- Contraste suffisant sur les surfaces verre

## Exemple de page refonte (avant / après)

### Avant (basique)
```html
<h1>Bus</h1>
<table border="1">
    <tr><td>Bus 1</td><td>Actif</td></tr>
</table>
<button>Ajouter</button>
```

### Après (Design System)
```html
<section class="ds-section">
    <div class="ds-section-header">
        <span class="ds-section-icon">🚌</span>
        <h2 class="ds-section-title">Mes bus</h2>
    </div>
    <div class="ds-section-body">
        <button class="ds-btn ds-btn-primary">+ Ajouter un bus 🚌</button>
        <div class="ds-table-wrap">
            <table class="ds-table">
                <!-- ... -->
            </table>
        </div>
    </div>
</section>
```

## Checkliste finale

- [ ] Titre de page avec icône
- [ ] Une seule action principale (bouton bleu)
- [ ] Composants `ds-*` utilisés
- [ ] Icônes SVG intégrées
- [ ] Aucun style inline, aucun script inline
- [ ] CSRF sur les formulaires POST
- [ ] Variables échappées avec `e()`
- [ ] Respect du responsive
- [ ] Testé sur mobile

## Fichiers de référence
- `docs/design-system/00-README.md` à `10-conventions-dev.md`
- `public/assets/css/design-system.css`
- `public/assets/icons/`
- `app/Views/layouts/app.php`