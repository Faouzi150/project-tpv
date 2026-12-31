# Utilisateurs & Comptes — console admin unique (`/utilisateurs`)

Console d’administration **réservée à l’administrateur d’entreprise** (`company_admin`,
403 strict pour tout autre rôle) pour gérer tous les comptes de connexion (`/login`) de
l’entreprise : chauffeurs, comptables et autres rôles. Elle remplace l’ancienne page
« Comptes chauffeurs » (`/chauffeurs/comptes`, qui redirige désormais vers
`/utilisateurs?role=driver`). Aucun changement de schéma : tout s’appuie sur les tables
existantes (`users`, `user_roles`, `drivers.user_id`) et sur les rôles seedés
(`seed_reference.sql`, scope `company` : `company_admin`, `manager`, `dispatcher`,
`accountant`, `fleet_manager`, `driver`).

## Installation

```sh
cd /Applications/MAMP/htdocs/project-tpv
unzip project-tpv-admin-users.zip
# L’extraction ne supprime pas les fichiers de l’ancienne page : retirez-les explicitement.
rm -f app/Controllers/DriverAccountController.php \
      app/Repositories/DriverAccountRepository.php \
      app/Views/drivers/accounts.php
```

## Fichiers ajoutés

- `app/Services/UserAccountService.php` — service commun : liste filtrable des comptes
  (rôle + recherche nom/email), création atomique en une seule transaction SQL (compte
  `users` actif + rôle `user_roles` + rattachement éventuel `drivers.user_id`), reset de
  mot de passe, activation/désactivation avec protection contre l’auto-désactivation.
- `app/Controllers/UserAccountController.php` — page `/utilisateurs`, création, reset,
  bascule de statut ; journalisation `user.account_created` / `user.password_reset` /
  `user.account_toggled` ; redirection de compatibilité de `/chauffeurs/comptes`.
- `app/Views/users/index.php` — formulaire de création, filtres (Tous / Chauffeurs /
  Comptables / Autres + recherche), tableau (nom, email, rôle, badge de statut, fiche
  chauffeur « Lié » / « Non lié », actions reset/statut), zéro JavaScript inline.
- `database/test_admin_users.php` — tests via le routeur (voir ci-dessous).

## Fichiers modifiés (versions complètes dans l’archive)

- `app/Routes/web.php` — import + routes `/utilisateurs…` gardées par
  `AuthMiddleware + TenantMiddleware + CsrfMiddleware + RoleMiddleware:company_admin` ;
  `GET /chauffeurs/comptes` redirige vers `/utilisateurs?role=driver` (403 inchangé pour
  un non-admin). Les anciennes routes POST de la page chauffeurs sont retirées.
- `app/Views/drivers/index.php` — raccourci « Comptes chauffeurs » → `/utilisateurs?role=driver`
  (visible par `company_admin` uniquement).
- `app/Views/dashboard/index.php` — entrée « Utilisateurs & Comptes » → `/utilisateurs`
  (visible par `company_admin` uniquement).
- `app/Views/finances/dashboard.php` — raccourci « Utilisateurs comptables » →
  `/utilisateurs?role=accountant` (visible par `company_admin` uniquement).
- `app/Views/partials/fleet_nav.php` — entrée « Utilisateurs » dans le menu principal de
  l’espace entreprise (visible par `company_admin` uniquement, sur toutes les pages).
- `database/test_admin_driver_accounts.php` — réduit à un test de compatibilité de la
  redirection (la couverture fonctionnelle est dans `test_admin_users.php`).

## Fichiers supprimés (à retirer lors de l’installation, voir commandes ci-dessus)

- `app/Controllers/DriverAccountController.php`
- `app/Repositories/DriverAccountRepository.php`
- `app/Views/drivers/accounts.php`

## Comportement

- **Création** : prénom, nom, email (format et unicité **globale** vérifiés), mot de passe
  (15 caractères minimum, 72 octets maximum, confirmation) et rôle. Les rôles proposés sont les rôles métier
  seedés (`driver`, `accountant`, `fleet_manager`, `manager`, `dispatcher`) — liste blanche
  stricte : `company_admin` est exclu (impossible de créer un second administrateur depuis
  cette console) et les rôles sur mesure éventuels ne sont pas proposés. Si le rôle est `driver`, une fiche chauffeur sans
  compte peut être sélectionnée : elle est rattachée au compte dans la même transaction
  (une fiche déjà rattachée est refusée ; une fiche d’une autre entreprise donne un 404).
- **Réinitialisation** : nouveau mot de passe + confirmation + case à cocher (contrôlée
  aussi côté serveur) ; lève tout verrouillage temporaire.
- **Désactivation** : `users.status = disabled` (valeur de l’ENUM du schéma) — la connexion
  est refusée, mais la fiche et tout l’historique (pleins, incidents, transactions) sont
  conservés. Un administrateur **ne peut pas se désactiver lui-même** (refus explicite,
  côté serveur et dans l’interface).
- **Isolation** : toute lecture/écriture porte `company_id` ; un `user_id` ou un
  `driver_id` d’une autre entreprise est introuvable (404), jamais divulgué.
- Zéro JavaScript inline (CSP stricte), formulaires pleine largeur et badges du Lot 8.

## Tests

```sh
cd /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_admin_users.php
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_admin_driver_accounts.php  # compatibilité redirection
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_crud.php               # non-régression Finances
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_crud.php               # non-régression parc
```
