# Skill : Glassmorphism UI

## Objectif
Créer des composants d'interface en style Glassmorphism (verre dépoli, profondeur, modernité) conformes à la charte graphique du projet et respectant la CSP stricte.

## Quand l'utiliser
- Création ou refonte d'une carte, d'une surface, d'un conteneur de contenu.
- Mise à jour d'un layout ou d'une section pour adopter l'esthétique verre dépoli.
- Définition de nouveaux tokens CSS liés au fond, aux bordures, aux ombres.

## Étapes

1. **Déclarer les tokens CSS** dans `public/assets/css/design-system.css` (`--ds-glass`, `--ds-glass-border`, `--ds-glass-blur`, `--ds-shadow`, etc.).
2. **Appliquer le fond dégradé** sur `<body>` via `--ds-bg-gradient`.
3. **Créer les surfaces verre** avec :
   - `background: var(--ds-glass)`
   - `backdrop-filter: var(--ds-glass-blur)`
   - `border: 1px solid var(--ds-glass-border)`
   - `border-radius: var(--ds-radius)`
   - `box-shadow: var(--ds-shadow)`
4. **Vérifier le contraste** du texte sur surface verre (WCAG AA minimum).
5. **Ne jamais utiliser de style inline** — tout passe par des classes CSS externes.
6. **Tester sur mobile** (taille réduite, lisibilité préservée).

## Exemple de code CSS

```css
.ds-card {
    background: var(--ds-glass);
    backdrop-filter: var(--ds-glass-blur);
    border: 1px solid var(--ds-glass-border);
    border-radius: var(--ds-radius);
    box-shadow: var(--ds-shadow);
    padding: var(--ds-space-4);
}
```

## Exemple de code PHP (vue)

```html
<div class="ds-card">
    <h2 class="ds-section-title">Mes bus 🚌</h2>
    <p class="ds-text-muted">Gérez votre parc de véhicules.</p>
</div>
```

## Règles à ne pas enfreindre
- ❌ Aucun style inline (`style="..."`)
- ❌ Pas de fond opaque blanc qui casse l'effet verre
- ❌ Texte illisible sur surface trop floue (contraste insuffisant)
- ✅ Toujours utiliser les tokens `--ds-*`
- ✅ Respecter `prefers-reduced-motion` si animation associée

## Fichiers de référence
- `docs/design-system/01-directions-artistique.md`
- `docs/design-system/02-tokens.md`
- `public/assets/css/design-system.css`