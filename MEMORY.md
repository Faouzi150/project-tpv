# MEMORY.md — Projet SaaS Gestion de Flotte de Bus (project-tpv)

## Stack & Environnement
- **Serveur local :** MAMP sur macOS (DocumentRoot pointé sur `public/`).
- **PHP :** 8.5.2 (`/Applications/MAMP/bin/php/php8.5.2/bin/php`), architecture MVC maison sans framework lourd (autoload PSR-4).
- **Base de données :** MySQL 8.0.44 (`utf8mb4_unicode_ci`, fuseau horaire forcé `SET time_zone = '+00:00'` sur chaque connexion PDO).

---

## 1. Base de données (terminée et validée le 2026-12-08)
**Fichiers** (dossier `database/`, importés dans cet ordre) :
1. `schema.sql` : 29 tables, 83 clés étrangères, 32 contraintes CHECK.
2. `triggers.sql` : 8 triggers + 3 procédures (conflits d'affectation, audit en ajout seul).
3. `seed_reference.sql` : 6 moyens de paiement, 8 rôles (2 plateforme, 6 entreprise), 79 permissions, 173 droits.
4. `seed_plans.sql` : 3 formules d'abonnement (DZD, `NULL` = illimité) :
   - `essentiel` : 5 bus, 10 chauffeurs, 2 utilisateurs, 3 600 DZD/mois, 36 000 DZD/an
   - `pro` : 25 bus, 45 chauffeurs, 6 utilisateurs, 10 800 DZD/mois, 108 000 DZD/an
   - `entreprise` : illimité, 27 000 DZD/mois, 270 000 DZD/an

**Règles SQL critiques :**
- Isolation : `company_id` sur toute table métier ; toute FK métier est composite `(company_id, id)`.
- `users.company_id` NULL = personnel plateforme (`CHECK` avec `user_type`).
- Suppression logique (`deleted_at`, `deleted_by`) ; email unique sur toute la plateforme (comptes supprimés inclus).
- `audit_logs` : ajout seul (`UPDATE`/`DELETE` refusés par trigger). `subscription_payments` : jamais supprimé.
- Conflits d'affectation : triggers en filet de sécurité (codes `51001`-`51032`), mais le service PHP doit appeler dans la même transaction `sp_assert_bus_available(...)` et `sp_assert_driver_available(...)`. Rejouer en cas de deadlock (`1213`).

---

## 2. Squelette MVC & Sécurité (Lots 1 & 2A — validés)
- **Entrées/Sorties :** `Request` supprime récursivement `company_id`, `deleted_at` et `deleted_by` des entrées. `Response` interdit les redirections externes.
- **Sessions & Sécurité :** Cookie `TSAAS_SID` (`HttpOnly`, `SameSite=Lax`), expiration 30 min d'inactivité / 8 h max. Protection CSRF (code `403` sous Apache), en-têtes CSP stricts sur toutes les réponses (`SecurityHeaders`), échappement systématique `e()`, `Validator`, `Audit` (`audit_logs`). Route `/demo` supprimée.

---

## 3. Identité & Isolation Multi-Tenant (Lot 2B — validé le 2026-12-11)
- **Authentification :** `Auth`, `AuthUser`, `Tenant` (contexte entreprise immuable par requête). Mot de passe ≥ 12 caractères (Argon2id/bcrypt), verrouillage 15 min après 5 échecs.
- **Middlewares :** `AuthMiddleware`, `GuestMiddleware`, `TenantMiddleware`, `PlatformMiddleware`, `PermissionMiddleware`, `RoleMiddleware`.
- **Dépôts (`app/Repositories/`) :**
  - `TenantRepository` : classe abstraite imposant `WHERE company_id = :company_id AND deleted_at IS NULL` et levant `NotFoundException` (`404`) sur accès croisé (11/11 tests validés via `database/test_tenant_isolation.php`).
  - `PlatformRepository`, `BusRepository`, `StopRepository`, `DriverRepository`, `CompanyRepository`, `PlanRepository`.
- **Routes actives :** `/login`, `POST /logout`, `/dashboard` (espace entreprise), `/admin/dashboard` (espace plateforme).
- **Comptes de test locaux :**
  - Super Admin : `superadmin@transport-saas.dz` (secret fourni à l’installation)
  - Entreprise 1 (Sétif) : `admin@trans-setif.dz` (secret fourni à l’installation)
  - Entreprise 2 (Alger) : `admin@alger-trans.dz` (secret fourni à l’installation)

---

## 4. Prochaine étape : Lot 3
- Inscription publique des entreprises (`GET/POST /inscription`).
- Validation/activation de l'entreprise et attribution de l'abonnement initial dans `/admin`.
- Création automatique des catégories financières par défaut (`is_system = 1`) lors de l'activation.

## Lot 3 — Validé (Onboarding, Activation & Catégories financières)
- **Routes & Vues :** `GET/POST /inscription` (`AuthController`, `app/Views/auth/register.php`), gestion des entreprises en attente et activation dans `/admin/dashboard` (`AdminController`, `app/Views/admin/dashboard.php`).
- **Workflow transactionnel :** création de `companies` (`pending`) + `users` (`pending`) + `user_roles` (`company_admin`) à l'inscription ; blocage de connexion avant activation ; activation par Super Admin (`active` + `activated_at`, création dans `subscriptions` avec formule choisie, journalisation `company.activated` dans `audit_logs`, insertion automatique des 8 catégories financières par défaut avec `is_system = 1` : 3 recettes et 5 dépenses).
- **Validation CLI :** `database/test_lot3_onboarding.php` (22/22 tests réussis).
## Lot 3 — Inscription publique, validation Super Admin et catégories financières par défaut (100% Validé)
- **Inscription publique :** `GET /inscription` et `POST /inscription`, validation stricte (`Validator`, mot de passe ≥ 12 car., unicités email et RC).
- **Statut d'attente :** Entreprise et administrateur créés en `status = 'pending'` avec rôle `company_admin`.
- **Contrôle d'accès :** Blocage pré-activation dans `Auth::attempt` et `TenantMiddleware`.
- **Espace Super Admin (`/admin/dashboard`) :** Consultation des demandes en attente, choix du plan (`plans`), validation (`/admin/companies/activate`) ou refus (`/admin/companies/reject`).
- **Activation transactionnelle :**
  - Statut passé à `active` + horodatage `activated_at`.
  - Création de l'abonnement actif dans `subscriptions`.
  - Création automatique des 8 catégories financières système (`transaction_categories` avec `is_system = 1`).
  - Traçabilité complète dans `audit_logs` (`action = 'company.activated'`).
- **Tests unitaires :** `database/test_lot3_onboarding.php` validé avec succès (22/22 assertions réussies).
## Lot 4 — Validé (Gestion de la Flotte, Équipages & Quotas d'abonnement)
- **Étape 1 (Repositories & Quotas) :** `SubscriptionRepository` (`current()`, `usage()`, `insertWithinQuota()` avec verrouillage ciblé `FOR UPDATE OF s` sur abonnement ouvert `trial`/`active`/`past_due`), `QuotaExceededException`, `BusRepository` & `DriverRepository` (`excludeId`, `search()` paginé avec échappement `%`, `create()` sous quota). Validé par `database/test_lot4_quotas.php` (21/21).
- **Étape 2 (Contrôleurs, Routes & Vues CRUD) :** `BusController`, `DriverController`, `DashboardController` enrichi avec jauges de quotas, vues `buses/*`, `drivers/*`, `partials/fleet_nav`, routes protégées par `AuthMiddleware`, `TenantMiddleware`, `CsrfMiddleware` et permissions (`buses.*`, `drivers.*`), suppression avec case de confirmation sans JS inline (CSP stricte), alertes permis expirés/sous 30 jours. Validé par `database/test_lot4_crud.php` (51/51).

## Lot 5 — Validé (Exploitation : Arrêts, Lignes, Services & Départs)
- **Étape 1 (Repositories, Exceptions & DepartureService) :** `StopRepository` étendu, `RouteRepository` (brouillon par défaut, itinéraire `route_stops` ≥ 2 arrêts, délais/distances croissants, garde-fous de suppression), `ServiceRepository` (`service_days` ISO 1..7, ligne figée après création), `DepartureRepository` (génération relançable jusqu'à 92 jours, statuts, capacité bus), `DepartureService` (`new DepartureService(null, false)` pour les écrans d'exploitation sans bloquer sur les documents bus avant le Lot 7, désaffectation/réaffectation transactionnelle, reprise sur deadlock) et exceptions `BusinessRuleException` / `ScheduleConflictException` (codes SQL `51010`–`51032` traduits en français). Validé à 111/111 par `database/test_lot5_repos.php`.
- **Étape 2 (Contrôleurs, Routes & Vues UI) :** `StopController`, `RouteController`, `ServiceController`, `DepartureController`, `ExploitationHelpers`, `DashboardController` mis à jour, navigation partagée `partials/fleet_nav.php`, routes `/arrets`, `/lignes`, `/services`, `/departs` protégées par `AuthMiddleware`, `TenantMiddleware`, `CsrfMiddleware` et permissions (`network.*`, `services.*`, `departures.*`), formulaires sans JS inline (CSP stricte), gestion des erreurs 422 / flashs en français. Validé à 166/166 par `database/test_lot5_crud.php`.

## Lot 6 — Étape 1 Validée (Parc, Conformité, Maintenance, Carburant, Incidents & Documents)
- **Repositories & Services :** `InsurancePolicyRepository`, `TechnicalInspectionRepository`, `MaintenanceRepository` (verrouillage ligne bus, refus d'immobiliser un bus déjà engagé, avancée kilométrique sans recul sur relevé récent, saisie d'historique plus ancien acceptée), `FuelLogRepository` (calcul litres/prix/total, consommation L/100 km, `transaction_id` laissé à NULL jusqu'au Lot 7), `IncidentRepository` (workflow `open` -> `in_progress` -> `resolved` -> `closed`, résolution obligatoire, `driverIdOfUser()`), `FleetAlertService` (vidange tous les 5 000 km à partir de la dernière maintenance préventive terminée avec alerte à 500 km ou moins, historique inconnu à partir de 4 500 km, expirations assurance/CT/permis à J-30) et `DocumentService` (stockage hors `public/`, nom aléatoire, détection MIME par `fileinfo`, max 5 Mo, SHA-256, permissions `0640`, `storage/documents/` ajouté à `.gitignore`). Validé à 214/214 par `database/test_lot6_repos.php`.

## Lot 7 — Partie 1 (Finances : transactions, liaison automatique, KPIs DZD)
- **Repositories :** `TransactionCategoryRepository` (CRUD catégories ; les catégories système `is_system = 1` ne peuvent être ni renommées, ni retypées, ni supprimées — `FINANCE_CATEGORY_SYSTEM_LOCKED` ; catégorie utilisée = type figé et suppression refusée), `TransactionRepository` (CRUD transactions manuelles : montant > 0, type imposé par la catégorie, contrôle bus/ligne/départ de la même entreprise, `finances.*` côté écrans en Partie 2 ; une transaction générée automatiquement est verrouillée — `FINANCE_TRANSACTION_AUTO`), `FinanceRepository` (KPIs lecture seule : `overview`, `byBus`, `byRoute`, `byCategory`, `monthlySeries`, formatteurs `—` sur division par zéro).
- **Liaison automatique (`app/Services/FinanceSyncService.php`) :** un plein engendre une dépense « Carburant » et une maintenance `done` avec coût > 0 une dépense « Entretien & Réparations », dans la même transaction SQL que l'écriture source (`FuelLogRepository::record/update/delete`, `MaintenanceRepository::schedule/update/complete/cancel/delete`). Réconciliation idempotente par `transaction_id` puis par référence `FUEL-{id}` / `MAINT-{id}` (restauration plutôt que doublon) ; montant 0 = pas de transaction (CHECK `amount > 0`), suppression/annulation de la source = liaison débranchée + transaction supprimée logiquement. Auteur = paramètre explicite, sinon `Auth::id()` (les contrôleurs carburant/maintenance le passent) ; sans auteur (CLI), liaison différée rattrapable par `backfill()` — le test Lot 6 existant reste donc inchangé et vert.
- **Mise en place :** `database/lot7_setup.php` (idempotent, `--dry-run` possible) : complète les 8 catégories système des entreprises existantes et rattache les pleins/maintenances déjà enregistrés. Aucun changement à `schema.sql`.
- **Tests :** `database/test_lot7_repos.php` (CRUD + isolation, synchro carburant/maintenance anti-doublon, KPIs bus/ligne/catégories/mensuel, cas sans km ni transactions, non-régression rapide Lot 6 dont le blocage 51012). Écrans Finances et export CSV réservés à la Partie 2.
