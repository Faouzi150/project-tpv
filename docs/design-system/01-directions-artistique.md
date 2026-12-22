# 01 — Direction artistique & Glassmorphism

## 🎨 Style visuel fondamental

Le style visuel de l'application repose sur le **Glassmorphism** : surfaces semblables à du verre dépoli, profondeur, légèreté et modernité.

### Caractéristiques principales

| Élément | Règle |
|---------|-------|
| **Fond** | Dégradé immersif (bleu nuit profond → indigo → violet sombre) sur tout le corps de page |
| **Surfaces** | Verre dépoli blanc semi-transparent (`rgba(255,255,255,0.45–0.65)`) |
| **Bordures** | Fines, semi-transparentes (`rgba(255,255,255,0.30–0.45)`) |
| **Flou** | `backdrop-filter: blur(12px–20px) saturate(160–180%)` sur les surfaces verre |
| **Ombres** | Douces, diffuses, pas de bords durs (`0 10px 30px rgba(0,0,0,0.15–0.25)`) |
| **Rayons** | Coins arrondis généreux (`12px–20px`) |
| **Accent** | Bleu électrique pour les actions primaires |
| **États** | Vert (succès), Amber (attention), Rouge (danger), Bleu (information) |

### Ambiance recherchée

- **Légèreté** : l'interface semble flotter, pas écrasante
- **Profondeur** : superposition de couches verre qui créent de la hiérarchie
- **Modernité** : esthétique actuelle, inspirée des systèmes d'exploitation modernes et des applications mobiles
- **Immersivité** : le fond dégradé remplit l'écran sans être agressif

### Règles d'usage du verre

1. **Ne jamais placer de texte long sur une surface très floue** : privilégier une opacité de fond suffisante pour garantir la lisibilité (contraste WCAG AA minimum).
2. **Limiter le nombre de couches verre** : maximum 3 niveaux de superposition pour éviter la confusion visuelle.
3. **Toujours une bordure fine** sur chaque surface verre pour la détacher du fond.
4. **Éviter le blur sur les zones de saisie** : les champs de texte doivent rester nets et clairs.

### Palette de référence (détail dans 02-tokens.md)

- Fond : dégradé linéaire `135deg` du bleu nuit (`#0f172a`) au violet indigo (`#312e81`)
- Surface verre : `rgba(255, 255, 255, 0.52)`
- Bordure verre : `rgba(255, 255, 255, 0.40)`
- Accent primaire : `#2563eb` (bleu), survol `#1d4ed8`
- Texte principal : `#f8fafc` sur fond sombre, `#0f172a` sur surface verre claire

---

## 🧭 Principes UX intégrés à la direction artistique

Chaque choix visuel doit servir l'utilisateur débutant :

- **Couleur = signification** : une seule couleur pour l'action principale (bleu), jamais deux couleurs pour la même action.
- **Icône avant texte** : chaque bouton important doit être accompagné d'une icône ou d'un emoji reconnaissable.
- **Espacement généreux** : éviter la densité, laisser respirer les éléments.
- **Taille tactile confortable** : minimum 44px pour tout élément cliquable.
- **Retour visuel immédiat** : survol, clic, succès, erreur doivent être signalés visuellement.

---

## 📄 Fichiers associés

- `02-tokens.md` — valeurs CSS concrètes
- `04-composants.md` — composants glassmorphism prêts à l'emploi
- `skill-glassmorphism-ui.md` — compétence Cline pour implémenter