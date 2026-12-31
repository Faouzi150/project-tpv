# Transport SaaS

SaaS multi-entreprises de gestion de transport par autobus : PHP MVC, MySQL (PDO), MAMP.

## Installation locale (MAMP)
1. Importer dans phpMyAdmin, dans cet ordre :
   - `database/schema.sql`
   - `database/triggers.sql`
   - `database/seed_reference.sql`
   - `database/seed_plans.sql`
2. Copier `.env.example` en `.env` et adapter les paramètres MySQL (compte applicatif dédié).
3. MAMP > Préférences > Serveur : Document Root = `.../project-tpv/public`, puis redémarrer les serveurs.
4. Initialiser le Super Administrateur de la plateforme :
   ```bash
   read -rs -p 'Mot de passe admin : ' SEED_ADMIN_PASSWORD; echo
   SEED_ADMIN_PASSWORD="$SEED_ADMIN_PASSWORD" php database/seed_super_admin.php
   unset SEED_ADMIN_PASSWORD
   ```
5. Injecter les données de démonstration multi-entreprises :
   ```bash
   read -rs -p 'Mot de passe démo Sétif : ' DEMO_SETIF_PASSWORD; echo
   read -rs -p 'Mot de passe démo Alger : ' DEMO_ALGER_PASSWORD; echo
   DEMO_SETIF_PASSWORD="$DEMO_SETIF_PASSWORD" DEMO_ALGER_PASSWORD="$DEMO_ALGER_PASSWORD" php database/seed_demo_data.php
   unset DEMO_SETIF_PASSWORD DEMO_ALGER_PASSWORD
   ```
6. Lancer la suite de tests d'isolation multi-entreprises :
   ```bash
   php database/test_tenant_isolation.php
   ```

## Accès applicatif
- Connexion : `/login`
- Espace Entreprise (Tenant) : `/dashboard`
- Espace Administration Plateforme : `/admin/dashboard`
- Déconnexion : `POST /logout`

## Règles de sécurité & Architecture
- **Isolation Multi-Tenants** : Toutes les requêtes des entreprises dérivent de `TenantRepository` qui impose immuablement `WHERE company_id = :company_id AND deleted_at IS NULL`.
- **Accès Plateforme** : `PlatformRepository` pour les données globales (`plans`, `companies`), réservé à `/admin`.
- **Authentification & Verrouillage** : Verrouillage automatique du compte après 5 échecs consécutifs (`security.login.max_attempts`) pendant 15 minutes (`security.login.lock_minutes`).
- **CSRF & Sessions** : Cookie de session `TSAAS_SID` HttpOnly, SameSite Lax, jetons CSRF requis sur toutes les mutations d'état (`POST`, `PUT`, `DELETE`).
- Seul le dossier `public/` est exposé au web.
- `.env` n'est jamais versionné ni partagé.
- Journaux d'audit et applicatifs : `storage/logs/` et table `audit_logs`.

Production : `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://votre-domaine`.
Voir `docs/security/` pour le virtual host TLS, les droits SQL et le rapport avant déploiement.
