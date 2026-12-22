# 08 — Accessibilité & lisibilité

## ♿ Objectif

L'application doit être utilisable par tous, y compris les personnes avec des limitations visuelles, motrices ou cognitives, et les utilisateurs peu expérimentés.

---

## 👁 Contraste & lisibilité

| Élément | Exigence |
|---------|----------|
| Texte normal sur fond sombre | Contraste WCAG AA minimum (4.5:1) |
| Texte sur surface verre | Contraste WCAG AA minimum (4.5:1) |
| Texte large (>18px ou 14px gras) | Contraste WCAG AA minimum (3:1) |
| Composants d'interface (boutons, inputs) | Contraste WCAG AA minimum (3:1) |

**Ne jamais compter sur la couleur seule** pour véhiculer une information. Toujours associer :
- Une icône ou un emoji
- Un texte explicatif
- Un motif ou une bordure

---

## ⌨ Navigation au clavier

- Tous les éléments interactifs sont accessibles au clavier (Tab)
- Focus visible sur tous les éléments interactifs (anneau de couleur accent)
- Ordre de tabulation logique
- Pas de piège au clavier (pas de focus bloqué)

---

## 🏷 Labels et champs de formulaire

- Chaque `<input>`, `<select>`, `<textarea>` a un `<label>` associé (`for` / `id`)
- Les messages d'erreur sont liés au champ (`aria-describedby` ou adjacents)
- Pas de placeholder comme seul libellé (le placeholder disparaît quand on tape)

---

## 🧠 Langage simple

- Phrases courtes (maximum 20 mots)
- Mots courants du quotidien
- Pas de jargon technique
- Un concept par phrase

---

## 🖼 Images et icônes

- Icônes décoratives : `alt=""` (le texte à côté porte l'information)
- Icônes fonctionnelles sans texte : `alt` décrivant l'action (ex: `alt="Supprimer"`)
- Images porteuses d'information : `alt` descriptif

---

## 📄 Structure sémantique

- `<h1>` unique par page, suivi de `<h2>`, `<h3>` dans l'ordre
- `<main>` pour le contenu principal
- `<nav>` pour la navigation
- `<section>` pour regrouper du contenu thématique
- `<button>` pour les actions, `<a>` pour la navigation

---

## ♿ Exemple de bouton accessible

```html
<button class="ds-btn ds-btn-primary" aria-label="Ajouter un nouveau bus">
  <img src="/assets/icons/bus.svg" alt="" width="20" height="20">
  Ajouter un bus 🚌
</button>
```

---

## 📄 Fichiers associés

- `02-tokens.md` — variables de couleur et de contraste
- `03-regles-ux.md` — règles UX incluant l'accessibilité cognitive
- `07-responsivite.md` — responsive pour l'accessibilité mobile