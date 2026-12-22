# 03 — Règles UX appliquées à la conception

Les 8 règles ci-dessous sont **non négociables**. Elles doivent guider chaque décision de conception UI/UX et de développement frontend.

---

## 1. Simplicité absolue

**Règle :** chaque écran = une action principale clairement identifiée. Pas de fonctionnalité cachée.

### Application concrète

| ❌ À éviter | ✅ À privilégier |
|-------------|------------------|
| Plusieurs boutons d'action principaux sur le même écran | Un seul bouton d'action principale (bleu) par écran |
| Menus déroulants imbriqués | Navigation plate, accès direct |
| Jargon technique ("API", "CRUD", "repository", "endpoint") | Mots du quotidien ("ajouter", "modifier", "supprimer", "enregistrer") |
| Formulaires longs sur une seule page | Formulaires courts, étapes claires |

### Exemple de texte

- ❌ "Veuillez procéder à l'enregistrement du véhicule dans le registre du parc automobile."
- ✅ "Ajouter un bus 🚌"

---

## 2. Approche visuelle

**Règle :** privilégier les icônes, illustrations, emojis et repères visuels sur le texte explicatif.

### Application concrète

- Chaque section importante commence par une **icône SVG** ou un **emoji**.
- Les états vides affichent une **illustration simple** + un **bouton d'action clair**.
- Les badges d'état utilisent une **couleur sémantique** (vert = tout va bien, rouge = attention).
- Les titres de sections sont courts et accompagnés d'une icône.

### Exemple

```html
<div class="ds-section">
  <span class="ds-icon">🚌</span>
  <h2>Mes bus</h2>
  <p>Gérez les véhicules de votre entreprise.</p>
</div>
```

---

## 3. Interactions intuitives

**Règle :** faciliter les actions avec des boutons clairs, des raccourcis et des interactions directes.

### Application concrète

- Les boutons sont libellés par l'action, pas par la méthode technique.
  - ❌ "Soumettre" / "Valider le formulaire"
  - ✅ "Ajouter un bus" / "Enregistrer le plein" / "Déclarer l'incident"
- Les boutons principaux sont **bleux**, bien visibles, avec une cible tactile ≥ 44px.
- Les actions secondaires sont discrètes (texte ou contour léger).
- Le retour visuel est immédiat au survol et au clic.

---

## 4. Moins de saisie

**Règle :** réduire au maximum le besoin de taper du texte ou de remplir des formulaires.

### Application concrète

- Utiliser des **sélecteurs (dropdown)** au lieu de champs texte quand les valeurs sont connues.
- Utiliser des **cases à cocher** et des **boutons radio** pour les choix binaires ou multiples.
- Pré-remplir autant que possible (date du jour, utilisateur connecté, entreprise actuelle).
- Détecter automatiquement ce qui peut l'être (ex: immatriculation suggérée, kilométrage précédent).
- Éviter les champs obligatoires inutiles.
- Regrouper les champs liés dans une carte verre avec une légende claire.

---

## 5. Navigation fluide

**Règle :** permettre aux utilisateurs d'accomplir leurs tâches avec le minimum de clics possible.

### Application concrète

- Navigation principale toujours visible (barre supérieure ou tiroir mobile).
- Maximum **3 clics** pour atteindre n'importe quelle fonctionnalité courante.
- Fil d'Ariane ou indication claire de l'endroit où l'on se trouve.
- Bouton "Retour" ou lien vers le dashboard toujours accessible.
- Lien direct depuis les alertes vers la page concernée (ex: alerte permis expiré → page chauffeur).

---

## 6. Guidage intelligent

**Règle :** utiliser des icônes SVG personnalisées, des boutons explicites et des indications visuelles qui orientent naturellement l'utilisateur.

### Application concrète

- **États vides** : illustration + texte explicatif court + bouton d'action principal.
  - Exemple : "Aucun bus enregistré pour le moment" + bouton "+ Ajouter un premier bus 🚌"
- **Boutons explicites** : le libellé dit exactement ce qui va se passer.
- **Indications visuelles** : flèches, badges "Nouveau", points d'attention, surbrillance des éléments importants.
- **Aides contextuelles** : infobulles simples sur les icônes complexes (pas de texte volumineux).

---

## 7. Animations utiles

**Règle :** intégrer des effets, animations et transitions élégants pour rendre l'expérience vivante, sans ralentir ni perturber.

### Application concrète

- Apparition douce des cartes et sections (`fade-in`, 250ms).
- Survol des boutons (léger changement de couleur + ombre).
- Transition des flashs (apparition/disparition douce).
- **Interdiction :**
  - Animations qui bloquent l'utilisation
  - Son automatique
  - Mouvements incessants ou distractifs
  - Parallaxe qui gêne la lecture
- Respecter `prefers-reduced-motion: reduce` (désactiver les animations si l'utilisateur le demande).

---

## 8. Hiérarchie visuelle claire

**Règle :** mettre en évidence les actions importantes et éviter toute surcharge cognitive.

### Application concrète

- Une seule couleur pour l'action principale (bleu électrique `#2563eb`).
- Les titres utilisent des tailles décroissantes : `2xl` → `xl` → `lg` → `base`.
- Pas plus de 2 polices différentes sur l'ensemble de l'application.
- Pas plus de 3 couleurs de fond différentes par écran.
- Les informations secondaires sont en gris atténué, pas en noir pur.
- Les actions dangereuses (suppression) sont visuellement distinctes (rouge, confirmation requise).

---

## 📋 Checkliste UX avant chaque écran

- [ ] Une seule action principale évidente ?
- [ ] Icône ou emoji sur chaque section importante ?
- [ ] Texte simple, pas de jargon ?
- [ ] Formulaire court, peu de champs à remplir ?
- [ ] Navigation accessible en ≤ 3 clics ?
- [ ] État vide prévu avec bouton d'action ?
- [ ] Animation utile, pas distractive ?
- [ ] Hiérarchie claire (titre > sous-titre > texte) ?
- [ ] Cible tactile ≥ 44px ?
- [ ] Contraste suffisant sur les surfaces verre ?

---

## 📄 Fichiers associés

- `04-composants.md` — composants déjà conçus selon ces règles
- `05-icones-emojis.md` — jeu d'icônes et emojis autorisés
- `skill-ux-debutant.md` — compétence Cline pour appliquer ces règles