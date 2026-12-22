# 07 — Responsive design & breakpoints

## 📱 Approche mobile-first

L'application est conçue d'abord pour les petits écrans, puis adaptée aux grands écrans.

---

## 📐 Breakpoints

| Breakpoint | Valeur | Usage |
|------------|--------|-------|
| Mobile | < 760px | Tiroir de navigation, formulaires pleine largeur, tableaux avec défilement |
| Tablette | 760px – 1024px | Navigation latérale possible, cartes en 2 colonnes |
| Desktop | > 1024px | Navigation complète, tableaux larges, grille de cartes |

---

## 🧭 Navigation mobile

Le tiroir de navigation existant (CSS pur, case à cocher) est conservé et embelli :

- Bouton "☰ Menu" bien visible (cible ≥ 44px)
- Navigation en panneau sous l'en-tête sur mobile
- Liens en pleine hauteur de ligne, faciles à taper

---

## 📊 Tableaux sur mobile

- Conteneur `.ds-table-wrap` avec `overflow-x: auto`
- Police légèrement réduite (0.88rem)
- Cellules avec espacement réduit

---

## ✍️ Formulaires sur mobile

- Chaque champ descend sous son libellé (pas de mise en côte à côte)
- Champs en pleine largeur (100%)
- Boutons en pleine largeur, hauteur minimale 44px

---

## 🎨 Cartes et sections sur mobile

- Padding réduit (`var(--space-3)` au lieu de `var(--space-4)`)
- Titres légèrement plus petits
- Espacement entre sections réduit

---

## 📱 Exemple de media queries

```css
@media (max-width: 760px) {
  body { font-size: 15px; }
  main { padding: 0 var(--space-3) var(--space-6); }
  .ds-card { padding: var(--space-3); }
}

@media (max-width: 420px) {
  main { padding: 0 var(--space-2) var(--space-4); }
}
```

---

## ✅ Checkliste responsive

- [ ] Navigation accessible en un clic sur mobile (bouton Menu)
- [ ] Cibles tactiles ≥ 44px
- [ ] Texte lisible sans zoom (minimum 14px)
- [ ] Formulaires utilisables à une main
- [ ] Tableaux défilent horizontalement sans casser le layout
- [ ] Pas de dépassement d'écran

---

## 📄 Fichiers associés

- `02-tokens.md` — variables d'espacement
- `04-composants.md` — composants avec variantes responsive
- `public/assets/css/design-system.css` — media queries implémentées