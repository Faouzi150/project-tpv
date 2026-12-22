# Skill : Icônes SVG personnalisées

## Objectif
Créer et intégrer une icône SVG personnalisée dans le Design System, respectant les normes de taille, de couleur et d'accessibilité.

## Quand l'utiliser
- Ajout d'une nouvelle icône pour une fonctionnalité.
- Remplacement d'une icône manquante ou peu claire.
- Intégration d'une icône dans un bouton, une carte, un badge.

## Règles des icônes SVG

| Règle | Valeur |
|-------|--------|
| Dossier | `public/assets/icons/` |
| Taille viewBox | 24×24 |
| Trait | Arrondi, épaisseur cohérente |
| Couleur | `currentColor` (héritée) |
| Remplissage | Aucun (trait uniquement) sauf indication contraire |
| Nom | kebab-case, singulier (`bus.svg`, `driver.svg`) |
| Script | Interdit (pas de `<script>` dans le SVG) |

## Étapes

1. **Créer le fichier SVG** dans `public/assets/icons/` avec viewBox `0 0 24 24`.
2. **Utiliser `currentColor`** pour l'attribut `stroke` ou `fill` de façon à ce que l'icône prenne la couleur du texte parent.
3. **Intégrer dans la vue** avec une balise `` et des dimensions explicites (`width="20" height="20"`).
4. **Gérer l'accessibilité** :
   - Icône décorative (texte à côté) : `alt=""`
   - Icône fonctionnelle (seule, sans texte) : `alt` décrivant l'action, et `aria-label` sur le bouton parent.
5. **Prévoir un emoji de fallback** si l'icône ne charge pas (documenté dans `docs/design-system/05-icones-emojis.md`).

## Exemple de code SVG (`bus.svg`)

```xml
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">
    <rect x="2" y="7" width="20" height="10" rx="2"/>
    <circle cx="5.5" cy="18.5" r="1.5"/>
    <circle cx="17.5" cy="18.5" r="1.5"/>
    <path d="M2 7v-2h20v2"/>
</svg>
```

## Exemple d'intégration PHP

```html
<!-- Icône décorative avec texte -->
<button class="ds-btn ds-btn-primary">
    <img src="/assets/icons/bus.svg" alt="" width="20" height="20" class="ds-icon">
    Ajouter un bus 🚌
</button>

<!-- Icône fonctionnelle seule -->
<button class="ds-btn ds-btn-danger" aria-label="Supprimer">
    <img src="/assets/icons/delete.svg" alt="Supprimer" width="20" height="20">
</button>
```

## Fichiers de référence
- `docs/design-system/05-icones-emojis.md`
- `public/assets/icons/`