# 04 — Bibliothèque de composants

Tous les composants utilisent les tokens définis dans `02-tokens.md` et respectent la charte Glassmorphism de `01-directions-artistique.md`.

---

## 1. Carte verre (ds-card)

Conteneur principal pour regrouper du contenu sur une surface dépoli.

```html
<div class="ds-card">
  <div class="ds-card-body">
    <!-- Contenu ici -->
  </div>
</div>
```

**Classes :** `.ds-card`, `.ds-card-body`, `.ds-card-header` (optionnel)

---

## 2. Boutons

### Bouton primaire (action principale)
```html
<button class="ds-btn ds-btn-primary">+ Ajouter un bus 🚌</button>
```

### Bouton secondaire (action discrète)
```html
<button class="ds-btn ds-btn-secondary">Annuler</button>
```

### Bouton danger (suppression)
```html
<button class="ds-btn ds-btn-danger">Supprimer</button>
```

**Classes :** `.ds-btn`, `.ds-btn-primary`, `.ds-btn-secondary`, `.ds-btn-danger`

---

## 3. Champ de saisie (ds-input)

Champ avec icône à gauche pour guidage visuel.

```html
<div class="ds-input-group">
  <span class="ds-input-icon">📧</span>
  <input type="email" name="email" placeholder="votre@email.com" required>
</div>
```

**Classes :** `.ds-input-group`, `.ds-input-icon`, `.ds-input`

---

## 4. Select (ds-select)

```html
<div class="ds-input-group">
  <span class="ds-input-icon">📋</span>
  <select name="statut">
    <option value="">Choisir un statut</option>
    <option value="actif">Actif</option>
    <option value="inactif">Inactif</option>
  </select>
</div>
```

---

## 5. Badge d'état (ds-badge)

```html
<span class="ds-badge ds-badge-success">Actif ✅</span>
<span class="ds-badge ds-badge-warning">À surveiller ⚠️</span>
<span class="ds-badge ds-badge-danger">Expired ❌</span>
<span class="ds-badge ds-badge-info">Information ℹ️</span>
```

**Classes :** `.ds-badge`, `.ds-badge-success`, `.ds-badge-warning`, `.ds-badge-danger`, `.ds-badge-info`, `.ds-badge-neutral`

---

## 6. Alerte flash (ds-flash)

```html
<div class="ds-flash ds-flash-success">
  ✅ Opération réussie.
</div>
<div class="ds-flash ds-flash-error">
  ❌ Une erreur est survenue.
</div>
<div class="ds-flash ds-flash-warning">
  ⚠️ Attention : vérifiez les informations.
</div>
<div class="ds-flash ds-flash-info">
  ℹ️ Note importante.
</div>
```

**Classes :** `.ds-flash`, `.ds-flash-success`, `.ds-flash-error`, `.ds-flash-warning`, `.ds-flash-info`

---

## 7. État vide (ds-empty)

Affiché quand aucune donnée n'est disponible. Inclut une illustration et un bouton d'action.

```html
<div class="ds-empty">
  <div class="ds-empty-icon">🚌</div>
  <h3>Aucun bus enregistré</h3>
  <p>Vous n'avez pas encore ajouté de bus à votre parc.</p>
  <button class="ds-btn ds-btn-primary">+ Ajouter mon premier bus</button>
</div>
```

**Classes :** `.ds-empty`, `.ds-empty-icon`

---

## 8. Carte récapitulative / chiffre clé (ds-metric)

```html
<div class="ds-metric">
  <div class="ds-metric-icon">💰</div>
  <div class="ds-metric-value">12 500 DZD</div>
  <div class="ds-metric-label">Recettes du mois</div>
</div>
```

**Classes :** `.ds-metric`, `.ds-metric-icon`, `.ds-metric-value`, `.ds-metric-label`

---

## 9. Navigation principale (ds-nav)

Barre supérieure persistante + tiroir mobile (CSS pur, case à cocher).

```html
<nav class="ds-nav">
  <div class="ds-nav-brand">Transport SaaS 🚌</div>
  <ul class="ds-nav-list">
    <li><a href="/dashboard" class="ds-nav-link ds-nav-link-active">Tableau de bord</a></li>
    <li><a href="/bus">Bus 🚌</a></li>
    <li><a href="/chauffeurs">Chauffeurs 👤</a></li>
  </ul>
  <div class="ds-nav-user">
    <span>Connecté : admin@exemple.dz</span>
    <form method="post" action="/logout" class="ds-nav-logout">
      <button class="ds-btn ds-btn-danger ds-btn-sm">Déconnexion 🚪</button>
    </form>
  </div>
</nav>
```

**Classes :** `.ds-nav`, `.ds-nav-brand`, `.ds-nav-list`, `.ds-nav-link`, `.ds-nav-link-active`, `.ds-nav-user`, `.ds-nav-logout`

---

## 10. Tableau allégé (ds-table)

Tableau avec lignes verre et défilement horizontal sur mobile.

```html
<div class="ds-table-wrap">
  <table class="ds-table">
    <thead>
      <tr>
        <th>Bus 🚌</th>
        <th>Immatriculation</th>
        <th>État</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>Bus n°1</td>
        <td>AB-123-CD</td>
        <td><span class="ds-badge ds-badge-success">Actif</span></td>
        <td><button class="ds-btn ds-btn-sm ds-btn-primary">Modifier</button></td>
      </tr>
    </tbody>
  </table>
</div>
```

**Classes :** `.ds-table-wrap`, `.ds-table`

---

## 11. Section (ds-section)

Conteneur de section avec titre et icône.

```html
<section class="ds-section">
  <div class="ds-section-header">
    <span class="ds-section-icon">📊</span>
    <h2 class="ds-section-title">Vue d'ensemble</h2>
  </div>
  <div class="ds-section-body">
    <!-- Contenu -->
  </div>
</section>
```

**Classes :** `.ds-section`, `.ds-section-header`, `.ds-section-icon`, `.ds-section-title`, `.ds-section-body`

---

## 12. Bouton petit (ds-btn-sm)

Version réduite pour les actions dans les tableaux.

```html
<button class="ds-btn ds-btn-primary ds-btn-sm">Modifier</button>
```

---

## 📐 Règles d'utilisation des composants

| Règle | Description |
|-------|-------------|
| Un seul bouton primaire par écran | L'action principale doit être unique et évidente |
| Icône ou emoji sur chaque bouton important | Aide à la reconnaissance visuelle |
| Pas de style inline | Toutes les classes viennent de `design-system.css` |
| Cible tactile ≥ 44px | Tous les boutons et liens cliquables |
| États de surcharge gérés | Prévoir l'état vide, l'erreur, le succès |

---

## 📄 Fichiers associés

- `02-tokens.md` — variables CSS utilisées par les composants
- `01-directions-artistique.md` — charte graphique Glassmorphism
- `public/assets/css/design-system.css` — implémentation des composants
- `app/Views/partials/` — partials PHP réutilisables pour ces composants