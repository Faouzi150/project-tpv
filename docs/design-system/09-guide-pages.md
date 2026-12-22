# 09 — Guide page par route

Ce guide détaille, pour chaque route de `app/Routes/web.php`, la conception attendue selon le Design System.

---

## 🔐 Authentification

### GET/POST /login — Connexion
- **Titre :** Connexion 🔐
- **Icône principale :** 🔐 ou 👤
- **Action principale :** Bouton bleu "Se connecter"
- **Champs :** Email, Mot de passe (2 champs maximum)
- **Texte :** Simple, pas d'explication technique
- **Lien :** S'inscrire (si pas encore de compte)

### GET/POST /inscription — Inscription entreprise
- **Titre :** Créer mon entreprise 🏢
- **Icône principale :** 🏢 ou 🚌
- **Action principale :** Bouton bleu "Créer mon compte"
- **Champs minimaux :** Nom entreprise, email, mot de passe, choix du plan
- **Guidage :** Chaque champ avec icône, explications courtes

---

## 🏠 Espace Entreprise (Tenant)

### GET /dashboard — Tableau de bord entreprise
- **Titre :** Tableau de bord — [Nom entreprise] 🏠
- **Icône principale :** 🏠 ou 📊
- **Action principale :** Aucune (vue d'information)
- **Composants :** Cartes récapitulatives (chiffres clés), badges d'alerte, liste d'accès rapide
- **Navigation :** Tiroir latéral avec toutes les sections accessibles
- **Texte :** Chiffres en gros, libellés courts

### GET /bus — Gestion des bus 🚌
- **Titre :** Mes bus 🚌
- **Action principale :** Bouton "+ Ajouter un bus"
- **État vide :** "Aucun bus enregistré" + bouton d'ajout
- **Tableau :** Bus, immatriculation, état, actions (modifier/supprimer)

### GET /chauffeurs — Gestion des chauffeurs 👤
- **Titre :** Mes chauffeurs 👤
- **Action principale :** Bouton "+ Ajouter un chauffeur"
- **État vide :** "Aucun chauffeur enregistré" + bouton d'ajout
- **Champs :** Nom, téléphone, permis, statut

### GET /arrets — Arrêts 🚏
- **Titre :** Mes arrêts 🚏
- **Action principale :** Bouton "+ Ajouter un arrêt"
- **Champs :** Nom de l'arrêt, adresse, ville

### GET /lignes — Lignes 🛣️
- **Titre :** Mes lignes 🛣️
- **Action principale :** Bouton "+ Créer une ligne"
- **Détail :** Voir les arrêts d'une ligne

### GET /services — Services / horaires 🕒
- **Titre :** Mes services 🕒
- **Action principale :** Bouton "+ Créer un service"
- **Guidage :** Explication courte sur ce qu'est un service (horaires récurrents)

### GET /departs — Départs 🚌
- **Titre :** Mes départs 🚌
- **Action principale :** Bouton "+ Créer un départ"
- **Filtres :** Statut, date, bus, chauffeur
- **Actions :** Affecter, démarrer, terminer, annuler

### GET /maintenances — Maintenance 🔧
- **Titre :** Maintenance 🔧
- **Action principale :** Bouton "+ Nouvelle maintenance"
- **Alertes :** Vidange à J-X, contrôle technique expiré

### GET /carburant — Carburant ⛽
- **Titre :** Carburant ⛽
- **Action principale :** Bouton "+ Saisir un plein"
- **Champs minimaux :** Bus, date, litres, prix, kilométrage

### GET /incidents — Incidents 🚨
- **Titre :** Incidents 🚨
- **Action principale :** Bouton "+ Déclarer un incident"
- **Statuts :** Ouvert, en cours, résolu, fermé

### GET /documents — Documents 📄
- **Titre :** Documents 📄
- **Action principale :** Bouton "+ Ajouter un document"
- **Types :** Assurance, contrôle technique, permis, etc.

### GET /alertes — Alertes du parc ⚠️
- **Titre :** Alertes ⚠️
- **Composants :** Liste d'alertes avec badges de gravité, lien vers la page concernée

### GET /finances — Finances 💰
- **Titre :** Finances 💰
- **Composants :** Chiffres clés (recettes, dépenses, résultat), graphiques simples, liste des transactions
- **Action principale :** Bouton "+ Nouvelle transaction"

---

## 🛡 Espace Administration Plateforme (Super Admin)

### GET /admin/dashboard — Dashboard admin
- **Titre :** Espace Administration 🛡️
- **Action principale :** Valider ou refuser une entreprise en attente
- **Composants :** Liste des entreprises en attente, statistiques globales, boutons d'action par entreprise

---

## 📋 Règles communes à toutes les pages

| Règle | Application |
|-------|-------------|
| Un titre de page clair (h1) | Toujours présent, avec icône |
| Une action principale évidente | Bouton bleu, texte d'action |
| Navigation accessible | Tiroir ou barre supérieure en permanence |
| Flashs de retour | Succès/erreur/avis après chaque action |
| État vide géré | Illustration + bouton d'action si aucune donnée |
| Respect du CSP | Aucun style inline, aucun script inline |

---

## 📄 Fichiers associés

- `app/Routes/web.php` — liste complète des routes
- `04-composants.md` — composants à utiliser sur chaque page
- `skill-design-system-apply.md` — compétence Cline pour appliquer ce guide