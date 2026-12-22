# 06 — Animations & transitions

## 🎯 Philosophie

Les animations doivent **servir l'utilisateur**, pas le distraire. Pour un public peu expérimenté, une animation doit :

- Rassurer qu'une action a été prise en compte
- Guider l'œil vers l'élément important
- Rendre l'interface fluide sans jamais bloquer l'interaction

---

## ✅ Animations autorisées

| Animation | Durée | Usage |
|-----------|-------|-------|
| Apparition douce (`fade-in`) | 250ms | Cartes, sections, flashs au chargement |
| Glissement vers le haut (`slide-up`) | 300ms | Nouveaux éléments dans une liste |
| Survol bouton (`hover`) | 200ms | Changement léger de couleur + ombre |
| Clic bouton (`active`) | 100ms | Légère réduction d'échelle (0.98) |
| Apparition alerte | 300ms | Flash de succès/erreur/en garde |
| Transition de page | 250ms | Changement de section ou de vue |

---

## ❌ Animations interdites

- Animations qui bloquent l'utilisation (attente forcée)
- Son automatique
- Mouvements incessants ou distractifs (bannières défilantes, clignotements)
- Parallaxe qui gêne la lecture
- Fond animé vidéo ou GIF lourd

---

## 🛠 Implémentation CSS

Toutes les animations utilisent les tokens de transition :

```css
--ds-transition-fast: 150ms ease;
--ds-transition: 220ms ease;
--ds-transition-slow: 350ms ease;
```

### Exemple : fade-in

```css
.ds-fade-in {
  animation: dsFadeIn var(--ds-transition) ease forwards;
}

@keyframes dsFadeIn {
  from { opacity: 0; transform: translateY(8px); }
  to   { opacity: 1; transform: translateY(0); }
}
```

### Exemple : survol bouton

```css
.ds-btn-primary:hover {
  transform: translateY(-1px);
  box-shadow: var(--ds-shadow);
  transition: transform var(--ds-transition-fast), box-shadow var(--ds-transition-fast);
}
```

---

## ♿ Respect de prefers-reduced-motion

Si l'utilisateur a demandé la réduction des mouvements dans son système, toutes les animations sont désactivées :

```css
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after {
    animation-duration: 0.01ms !important;
    animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important;
    scroll-behavior: auto !important;
  }
}
```

---

## 📄 Fichiers associés

- `02-tokens.md` — variables de transition
- `04-composants.md` — composants avec états de survol
- `public/assets/css/design-system.css` — implémentation des animations