-- =============================================================================
--  SaaS multi-entreprises de transport par autobus : DONNEES DE REFERENCE (v1.0)
--  A executer APRES schema.sql et triggers.sql.
-- -----------------------------------------------------------------------------
--  Contenu : moyens de paiement, roles, permissions, droits de chaque role.
--  Re-executable sans danger (INSERT IGNORE) : apres ajout d'une permission,
--  relancer ce fichier suffit.
--
--  Principes
--  * Refus par defaut : un role n'a QUE les permissions listees ci-dessous.
--  * Code d'une permission = module.action  (ex. buses.edit, departures.assign).
--    view / create / edit / delete (suppression logique) + actions specifiques.
--  * *_own, incidents.report et fuel.create_own : le droit ne vaut que pour les
--    donnees du chauffeur connecte ; le SERVEUR doit verifier l'appartenance.
--  * Les permissions "platform.*" ne sont jamais accordees a un role entreprise
--    (la base l'interdit deja via la portee scope des roles).
--  * Hors de ce fichier : les formules d'abonnement (plans : prix, devise,
--    limites a decider) et les categories financieres de chaque entreprise
--    (creees par l'application a l'activation, avec is_system = 1).
-- =============================================================================

USE transport_saas;
SET NAMES utf8mb4;

-- Moyens de paiement
INSERT IGNORE INTO payment_methods (code, name) VALUES
  ('cash',          'Espèces'),
  ('bank_transfer', 'Virement bancaire'),
  ('cheque',        'Chèque'),
  ('card',          'Carte bancaire'),
  ('mobile',        'Paiement mobile'),
  ('other',         'Autre');

-- Roles
INSERT IGNORE INTO roles (code, name, scope) VALUES
  ('super_admin', 'Super administrateur', 'platform'),
  ('platform_support', 'Support plateforme (lecture seule)', 'platform'),
  ('company_admin', 'Propriétaire / administrateur', 'company'),
  ('manager', 'Responsable d''exploitation', 'company'),
  ('dispatcher', 'Planificateur', 'company'),
  ('accountant', 'Comptable', 'company'),
  ('fleet_manager', 'Responsable parc', 'company'),
  ('driver', 'Chauffeur', 'company');

-- Permissions
INSERT IGNORE INTO permissions (code, description) VALUES
  ('users.view', 'Voir les utilisateurs de l''entreprise'),
  ('users.create', 'Créer les utilisateurs de l''entreprise'),
  ('users.edit', 'Modifier les utilisateurs de l''entreprise'),
  ('users.delete', 'Supprimer les utilisateurs de l''entreprise'),
  ('company.view', 'Voir les paramètres de l''entreprise'),
  ('company.edit', 'Modifier les paramètres de l''entreprise'),
  ('buses.view', 'Voir les bus'),
  ('buses.create', 'Créer les bus'),
  ('buses.edit', 'Modifier les bus'),
  ('buses.delete', 'Supprimer les bus'),
  ('drivers.view', 'Voir les chauffeurs'),
  ('drivers.create', 'Créer les chauffeurs'),
  ('drivers.edit', 'Modifier les chauffeurs'),
  ('drivers.delete', 'Supprimer les chauffeurs'),
  ('drivers.view_own', 'Voir sa propre fiche chauffeur'),
  ('network.view', 'Voir les lignes et les arrêts'),
  ('network.create', 'Créer les lignes et les arrêts'),
  ('network.edit', 'Modifier les lignes et les arrêts'),
  ('network.delete', 'Supprimer les lignes et les arrêts'),
  ('services.view', 'Voir les services (plannings récurrents)'),
  ('services.create', 'Créer les services (plannings récurrents)'),
  ('services.edit', 'Modifier les services (plannings récurrents)'),
  ('services.delete', 'Supprimer les services (plannings récurrents)'),
  ('services.view_own', 'Voir ses propres services'),
  ('departures.view', 'Voir les départs'),
  ('departures.create', 'Créer les départs'),
  ('departures.edit', 'Modifier les départs'),
  ('departures.delete', 'Supprimer les départs'),
  ('departures.view_own', 'Voir ses propres départs'),
  ('departures.assign', 'Affecter les bus et les chauffeurs aux départs'),
  ('incidents.view', 'Voir les incidents'),
  ('incidents.create', 'Créer les incidents'),
  ('incidents.edit', 'Modifier les incidents'),
  ('incidents.delete', 'Supprimer les incidents'),
  ('incidents.view_own', 'Voir les incidents qui le concernent'),
  ('incidents.report', 'Déclarer un incident'),
  ('compliance.view', 'Voir les assurances et les contrôles techniques'),
  ('compliance.create', 'Créer les assurances et les contrôles techniques'),
  ('compliance.edit', 'Modifier les assurances et les contrôles techniques'),
  ('compliance.delete', 'Supprimer les assurances et les contrôles techniques'),
  ('maintenance.view', 'Voir la maintenance'),
  ('maintenance.create', 'Créer la maintenance'),
  ('maintenance.edit', 'Modifier la maintenance'),
  ('maintenance.delete', 'Supprimer la maintenance'),
  ('fuel.view', 'Voir le carburant'),
  ('fuel.create', 'Créer le carburant'),
  ('fuel.edit', 'Modifier le carburant'),
  ('fuel.delete', 'Supprimer le carburant'),
  ('fuel.create_own', 'Enregistrer ses propres pleins de carburant'),
  ('finances.view', 'Voir les recettes et les dépenses'),
  ('finances.create', 'Créer les recettes et les dépenses'),
  ('finances.edit', 'Modifier les recettes et les dépenses'),
  ('finances.delete', 'Supprimer les recettes et les dépenses'),
  ('documents.view', 'Voir les documents'),
  ('documents.create', 'Créer les documents'),
  ('documents.edit', 'Modifier les documents'),
  ('documents.delete', 'Supprimer les documents'),
  ('stats.view_all', 'Voir toutes les statistiques de l''entreprise'),
  ('stats.view_operations', 'Voir les statistiques d''exploitation'),
  ('stats.view_finance', 'Voir les statistiques financières'),
  ('stats.view_fleet', 'Voir les statistiques du parc'),
  ('audit.view', 'Consulter le journal d''audit de l''entreprise'),
  ('platform.companies.view', 'Voir les entreprises inscrites'),
  ('platform.companies.create', 'Créer une entreprise'),
  ('platform.companies.edit', 'Modifier une entreprise'),
  ('platform.companies.activate', 'Activer ou réactiver une entreprise'),
  ('platform.companies.suspend', 'Suspendre une entreprise'),
  ('platform.subscriptions.view', 'Voir les abonnements'),
  ('platform.subscriptions.edit', 'Gérer les abonnements'),
  ('platform.plans.view', 'Voir les formules d''abonnement'),
  ('platform.plans.edit', 'Gérer les formules d''abonnement'),
  ('platform.payments.view', 'Voir les paiements d''abonnement'),
  ('platform.payments.create', 'Enregistrer un paiement d''abonnement'),
  ('platform.stats.view', 'Voir les statistiques générales de la plateforme'),
  ('platform.audit.view', 'Consulter le journal d''audit de la plateforme'),
  ('platform.users.view', 'Voir le personnel de la plateforme'),
  ('platform.users.create', 'Créer un compte du personnel de la plateforme'),
  ('platform.users.edit', 'Modifier un compte du personnel de la plateforme'),
  ('platform.users.delete', 'Supprimer un compte du personnel de la plateforme');

-- Droits des roles

-- super_admin : toute la plateforme
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'super_admin' AND p.code LIKE 'platform.%';

-- platform_support : lecture seule (entreprises, abonnements, statistiques agregees)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'platform_support' AND p.code IN (
    'platform.companies.view',
    'platform.subscriptions.view',
    'platform.stats.view');

-- manager : exploitation complete, finances en lecture
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'manager' AND p.code IN (
    'company.view',
    'buses.view',
    'drivers.view',
    'network.view',
    'services.view',
    'departures.view',
    'incidents.view',
    'compliance.view',
    'maintenance.view',
    'fuel.view',
    'documents.view',
    'buses.create',
    'buses.edit',
    'drivers.create',
    'drivers.edit',
    'network.create',
    'network.edit',
    'services.create',
    'services.edit',
    'departures.create',
    'departures.edit',
    'incidents.create',
    'incidents.edit',
    'compliance.create',
    'compliance.edit',
    'maintenance.create',
    'maintenance.edit',
    'fuel.create',
    'fuel.edit',
    'documents.create',
    'documents.edit',
    'finances.view',
    'departures.assign',
    'stats.view_all');

-- dispatcher : reseau, services, departs, affectations
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'dispatcher' AND p.code IN (
    'buses.view',
    'drivers.view',
    'compliance.view',
    'maintenance.view',
    'documents.view',
    'network.view',
    'services.view',
    'departures.view',
    'incidents.view',
    'network.create',
    'network.edit',
    'services.create',
    'services.edit',
    'departures.create',
    'departures.edit',
    'incidents.create',
    'incidents.edit',
    'departures.assign',
    'stats.view_operations');

-- accountant : finances completes, le reste en lecture
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'accountant' AND p.code IN (
    'buses.view',
    'drivers.view',
    'network.view',
    'services.view',
    'departures.view',
    'incidents.view',
    'compliance.view',
    'maintenance.view',
    'fuel.view',
    'documents.view',
    'finances.view',
    'finances.create',
    'finances.edit',
    'finances.delete',
    'stats.view_finance');

-- fleet_manager : parc, conformite, maintenance, carburant
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'fleet_manager' AND p.code IN (
    'buses.view',
    'compliance.view',
    'maintenance.view',
    'buses.create',
    'buses.edit',
    'compliance.create',
    'compliance.edit',
    'maintenance.create',
    'maintenance.edit',
    'buses.delete',
    'compliance.delete',
    'maintenance.delete',
    'drivers.view',
    'services.view',
    'departures.view',
    'incidents.view',
    'fuel.view',
    'documents.view',
    'incidents.create',
    'incidents.edit',
    'fuel.create',
    'fuel.edit',
    'documents.create',
    'documents.edit',
    'stats.view_fleet');

-- driver : ses propres donnees (verification de propriete cote serveur)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'driver' AND p.code IN (
    'drivers.view_own',
    'network.view',
    'services.view_own',
    'departures.view_own',
    'incidents.view_own',
    'incidents.report',
    'fuel.create_own');

-- company_admin : tout l'espace entreprise, sauf les droits 'own' (inutiles) et les statistiques partielles (stats.view_all suffit)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
 WHERE r.code = 'company_admin' AND p.code NOT LIKE 'platform.%'
   AND p.code NOT IN ('drivers.view_own', 'services.view_own', 'departures.view_own', 'incidents.view_own', 'incidents.report', 'fuel.create_own', 'stats.view_operations', 'stats.view_finance', 'stats.view_fleet');

-- Verification (a lancer a la main) : nombre de droits par role
-- SELECT r.code, COUNT(*) AS nb_droits FROM roles r
--   JOIN role_permissions rp ON rp.role_id = r.id GROUP BY r.code ORDER BY r.scope, r.code;

-- Fin des donnees de reference
