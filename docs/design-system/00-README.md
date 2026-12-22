# Design System — Transport SaaS (project-tpv)

> **Objectif :** Fournir une référence unique pour concevoir et développer l'intégralité du frontend de l'application selon une direction artistique Glassmorphism moderne, immersive et adaptée aux utilisateurs peu expérimentés.

---

## 🎯 Public cible

Nos utilisateurs principaux :

- Ont une faible culture numérique et technique
- Lisent très peu de texte ; préfèrent les mots simples
- Sont réceptifs aux icônes, emojis, images, animations et interactions
- N'aiment pas les interfaces surchargées ou complexes
- Veulent accomplir leurs tâches rapidement, avec le moins d'efforts possible
- Préfèrent éviter de taper du texte ou de remplir des formulaires

---

## 🧠 Les 8 règles UX non négociables

1. **Simplicité absolue** : chaque fonctionnalité doit être compréhensible immédiatement.
2. **Approche visuelle** : privilégier les icônes, illustrations, repères visuels.
3. **Interactions intuitives** : boutons clairs, raccourcis, interactions directes.
4. **Moins de saisie** : réduire au maximum le besoin de taper du texte.
5. **Navigation fluide** : minimum de clics pour accomplir une tâche.
6. **Guidage intelligent** : SVG personnalisés, boutons explicites, indications visuelles.
7. **Animations utiles** : effets élégants sans ralentir ni perturber.
8. **Hiérarchie visuelle claire** : mettre en évidence les actions importantes, éviter la surcharge cognitive.

---

## 📂 Organisation des fichiers

```
docs/design-system/
├── 00-README.md              # Ce fichier (index)
├── 01-directions-artistique.md  # Charte graphique & Glassmorphism
├── 02-tokens.md              # Tokens CSS (couleurs, espacements, typographie)
├── 03-regles-ux.md           # Règles UX appliquées à la conception
├── 04-composants.md          # Bibliothèque de composants réutilisables
├── 05-icones-emojis.md       # Jeu d'icônes SVG & emojis autorisés
├── 06-animations.md          # Animations & transitions autorisées
├── 07-responsivite.md        # Responsive design & breakpoints
├── 08-accessibilite.md       # Accessibilité & lisibilité
├── 09-guide-pages.md         # Guide page par route (web.php)
└── 10-conventions-dev.md     # Conventions de développement frontend
```

---

## 🛠 Compétences Cline associées

Situées dans `.cline/skills/` :

| Skill | Rôle |
|-------|------|
| `skill-glassmorphism-ui.md` | Créer des composants glassmorphism conformes |
| `skill-ux-debutant.md` | Appliquer les règles UX pour utilisateurs peu expérimentés |
| `skill-frontend-php-css.md` | Développer une vue PHP du projet (CSP, layout, partials) |
| `skill-icones-svg.md` | Créer et intégrer une icône SVG personnalisée |
| `skill-design-system-apply.md` | Appliquer le design system complet sur une page |

---

## ⚠️ Règles techniques impératives (CSP)

L'application applique une **Content Security Policy stricte** :

- ❌ Aucun style inline (`style="..."`)
- ❌ Aucune balise `<script>`
- ❌ Aucun gestionnaire d'événement en ligne (`onclick`, `onchange`, etc.)
- ✅ Tout le CSS doit vivre dans un fichier externe (`public/assets/css/`)
- ✅ Tout JavaScript éventuel doit être externe

---

## 🚀 Comment utiliser ce Design System

1. Lire `01-directions-artistique.md` pour comprendre l'ambiance visuelle.
2. Consulter `02-tokens.md` pour les valeurs CSS à utiliser.
3. Suivre `03-regles-ux.md` pour chaque décision d'interface.
4. Réutiliser les composants de `04-composants.md`.
5. Intégrer les icônes de `05-icones-emojis.md`.
6. Appliquer les animations de `06-animations.md` avec parcimonie.
7. Vérifier le responsive avec `07-responsivite.md`.
8. Valider l'accessibilité avec `08-accessibilite.md`.
9. Suivre `09-guide-pages.md` pour chaque route de `web.php`.
10. Respecter `10-conventions-dev.md` lors du développement.

---

**Dernière mise à jour :** 20/12/2026  
**Projet :** project-tpv — SaaS de gestion de flotte de bus (PHP MVC, MySQL, MAMP)