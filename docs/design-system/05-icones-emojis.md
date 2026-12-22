# 05 — Icônes SVG & Emojis

## 🎨 Jeu d'icônes SVG personnalisé

Toutes les icônes SVG sont stockées dans `public/assets/icons/`. Elles suivent ces règles :

| Règle | Valeur |
|-------|--------|
| Taille | 24×24 viewBox |
| Trait | Arrondi, épaisseur cohérente |
| Couleur | `currentColor` (héritée du texte parent) |
| Remplissage | Aucune (trait uniquement) sauf indication contraire |
| Format | `.svg`, optimisé, sans balise `<script>` |
| Nom | kebab-case, singulier (ex: `bus.svg`, `driver.svg`) |

### Liste des icônes à créer

| Fichier | Usage | Emoji fallback |
|---------|-------|----------------|
| `bus.svg` | Gestion du parc / bus | 🚌 |
| `driver.svg` | Chauffeurs / conducteurs | 👤 |
| `stop.svg` | Arrêts de bus | 🚏 |
| `route.svg` | Lignes / itinéraires | 🛣️ |
| `service.svg` | Services / horaires | 🕒 |
| `departure.svg` | Départs / affectations | 🚌 |
| `fuel.svg` | Carburant / pleins | ⛽ |
| `maintenance.svg` | Maintenance / entretien | 🔧 |
| `insurance.svg` | Assurances | 🛡️ |
| `inspection.svg` | Contrôles techniques | 🔍 |
| `incident.svg` | Incidents / alertes | 🚨 |
| `document.svg` | Documents / fichiers | 📄 |
| `alert.svg` | Alertes du parc | ⚠️ |
| `user.svg` | Utilisateurs / comptes | 👤 |
| `logout.svg` | Déconnexion | 🚪 |
| `search.svg` | Recherche | 🔍 |
| `add.svg` | Ajouter / créer | ➕ |
| `edit.svg` | Modifier | ✏️ |
| `delete.svg` | Supprimer | 🗑️ |
| `success.svg` | Succès / validation | ✅ |
| `error.svg` | Erreur / échec | ❌ |
| `info.svg` | Information | ℹ️ |
| `home.svg` | Tableau de bord / Accueil | 🏠 |
| `money.svg` | Finances / argent | 💰 |
| `calendar.svg` | Date / planning | 📅 |
| `phone.svg` | Téléphone / contact | 📞 |
| `license.svg` | Permis / certification | 🪪 |

---

## 😊 Emojis autorisés par contexte

Utiliser les emojis avec parcimonie, toujours accompagnés d'un libellé texte clair.

| Contexte | Emojis recommandés |
|----------|-------------------|
| Bus / Véhicule | 🚌 🚐 🚍 |
| Chauffeur | 👤 🧑‍✈️ |
| Arrêt | 🚏 |
| Ligne / Itinéraire | 🛣️ 🛤️ |
| Carburant | ⛽ 🏪 |
| Maintenance | 🔧 🛠️ |
| Assurance | 🛡️ 📋 |
| Contrôle technique | 🔍 ✅ |
| Incident | 🚨 ⚠️ 🆘 |
| Document | 📄 📎 🗂️ |
| Alerte | ⚠️ 🚨 🔔 |
| Utilisateur | 👤 👥 🙋 |
| Déconnexion | 🚪 👋 |
| Succès | ✅ ✔️ 🎉 |
| Erreur | ❌ ⚠️ 🆘 |
| Information | ℹ️ 💡 |
| Argent / Finances | 💰 💵 💳 |
| Calendrier / Date | 📅 🗓️ |
| Recherche | 🔍 🔎 |
| Ajouter | ➕ ➕ |
| Modifier | ✏️ 📝 |
| Supprimer | 🗑️ ❌ |
| Accueil / Dashboard | 🏠 📊 |

### Règles d'usage des emojis

1. **Jamais seuls** : toujours accompagnés d'un texte libellé.
2. **Maximum 1 emoji par bouton ou titre** : éviter l'accumulation.
3. **Taille cohérente** : même taille que le texte adjacent (pas d'emoji géant).
4. **Pas d'emoji dans les messages d'erreur techniques** : garder un ton professionnel mais simple.

---

## 💡 Exemple d'intégration dans une vue PHP

```html
<button class="ds-btn ds-btn-primary">
  <img src="/assets/icons/bus.svg" alt="" width="20" height="20" style="vertical-align: middle; margin-right: 6px;">
  Ajouter un bus 🚌
</button>
```

> Note : l'attribut `alt=""` est utilisé car l'icône est décorative (le texte à côté porte l'information).

---

## 📄 Fichiers associés

- `public/assets/icons/` — dossier contenant tous les fichiers `.svg`
- `04-composants.md` — composants utilisant ces icônes
- `skill-icones-svg.md` — compétence Cline pour créer et intégrer des icônes SVG