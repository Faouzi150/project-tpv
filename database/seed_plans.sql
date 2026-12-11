-- =============================================================================
--  SaaS multi-entreprises de transport par autobus : FORMULES D'ABONNEMENT (v1.0)
--  A executer APRES schema.sql, triggers.sql et seed_reference.sql.
-- -----------------------------------------------------------------------------
--  Devise : DZD.  NULL dans une limite = illimite.
--  Idempotent (INSERT IGNORE, cle d'unicite = code) : on peut relancer ce
--  fichier sans creer de doublon. Une relance N'ECRASE PAS une formule deja
--  presente : pour changer un tarif ou une limite existants, passer par
--  l'interface d'administration (UPDATE sur plans), pas par ce fichier.
--  Le code d'une formule est unique meme apres suppression logique.
-- =============================================================================

USE transport_saas;
SET NAMES utf8mb4;

INSERT IGNORE INTO plans
  (code, name, price_monthly, price_yearly, currency, max_buses, max_drivers, max_users, is_active)
VALUES
  ('essentiel',  'Essentiel',   3600.00,  36000.00, 'DZD',    5,   10,    2, 1),
  ('pro',        'Pro',        10800.00, 108000.00, 'DZD',   25,   45,    6, 1),
  ('entreprise', 'Entreprise', 27000.00, 270000.00, 'DZD', NULL, NULL, NULL, 1);

-- Verification (a lancer a la main)
-- SELECT code, name, price_monthly, price_yearly, currency, max_buses, max_drivers, max_users FROM plans ORDER BY price_monthly;

-- Fin des formules d'abonnement
