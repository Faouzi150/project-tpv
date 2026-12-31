# Comptes chauffeurs — page administrateur (`/chauffeurs/comptes`)

Page dédiée et **réservée aux administrateurs d’entreprise** (`company_admin`) pour créer,
rattacher, désactiver/réactiver et réinitialiser les comptes de connexion (`/login`) des
chauffeurs. Aucun changement de schéma : tout s’appuie sur les tables existantes
(`users`, `user_roles`, `drivers.user_id`, rôle seedé `driver`).

## Installation

```sh
cd /Applications/MAMP/htdocs/project-tpv
unzip project-tpv-admin-driver-accounts.zip
```

## Fichiers ajoutés

- `app/Controllers/DriverAccountController.php` — page et actions (création, reset, statut),
  validation, audit (`driver.account_created`, `driver.password_reset`, `driver.account_toggled`).
- `app/Repositories/DriverAccountRepository.php` — création atomique en une seule transaction
  SQL (compte `users` actif + rôle `driver` + rattachement `drivers.user_id`), reset et
  activation/désactivation, liste des chauffeurs avec état de compte et dernière action.
- `app/Views/drivers/accounts.php` — tableau des chauffeurs (badges « Compte actif » /
  « Sans compte » / « Désactivé », email, dernière action), formulaire de création et
  formulaires par ligne (reset avec confirmation, bascule de statut).
- `database/test_admin_driver_accounts.php` — tests via le routeur (création, doublons,
  validations, reset, désactivation, connexions réelles, 403/404, CSRF, audit).

## Fichiers modifiés (versions complètes dans l’archive)

- `app/Routes/web.php` — import + 4 routes `/chauffeurs/comptes…` gardées par
  `AuthMiddleware + TenantMiddleware + CsrfMiddleware + RoleMiddleware:company_admin`
  (403 strict pour un chauffeur ou tout rôle non administrateur ; 404 si la fiche ou le
  compte appartient à une autre entreprise).
- `app/Views/drivers/index.php` — lien « Comptes chauffeurs » (visible par `company_admin`).
- `app/Views/dashboard/index.php` — entrée « Comptes chauffeurs » dans « Accès rapide »
  (visible par `company_admin`).
- `public/assets/css/saas-tokens.css` — style des blocs dépliants `<details>` de
  réinitialisation (Lot 8).

## Comportement

- **Création** : fiche chauffeur sans compte + email (format et unicité **globale** vérifiés)
  + mot de passe (15 caractères minimum, 72 octets maximum, confirmation) → compte créé actif, rôle `driver`,
  fiche rattachée. Le chauffeur se connecte ensuite sur `/login` avec cet email.
- **Réinitialisation** : nouveau mot de passe + confirmation + case à cocher (contrôlée aussi
  côté serveur) ; lève tout verrouillage temporaire.
- **Désactivation** : `users.status = disabled` — la connexion est refusée, mais la fiche
  chauffeur et tout l’historique (pleins, incidents, transactions) sont conservés.
  La réactivation redonne accès immédiatement.
- Zéro JavaScript inline (CSP stricte), formulaires pleine largeur et badges du Lot 8.

## Tests

```sh
cd /Applications/MAMP/bin/php/php8.5.2/bin/php database/test_admin_driver_accounts.php
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_crud.php   # non-régression Finances
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_crud.php   # non-régression parc
```
