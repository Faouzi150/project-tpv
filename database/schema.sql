-- =============================================================================
--  SaaS multi-entreprises de transport par autobus : SCHEMA (version 1.0)
--  Cible : MySQL 8.0.16 ou plus (CHECK et colonnes generees appliques).
--          En MySQL 5.7, les CHECK sont ignores sans erreur : ne pas utiliser.
-- -----------------------------------------------------------------------------
--  Conventions
--  * Toute table metier porte company_id (NOT NULL) = cle d'isolation.
--  * Toute FK vers une table metier est COMPOSITE (company_id, x_id) vers
--    table(company_id, id) : une reference inter-entreprises est impossible.
--  * Aucune FK n'utilise ON DELETE/ON UPDATE : comportement RESTRICT partout.
--  * Suppression logique : deleted_at / deleted_by (jamais de DELETE metier).
--    Les unicites "parmi les lignes non supprimees" passent par des colonnes
--    generees (xxx_key) qui valent NULL quand la ligne est supprimee.
--  * Dates et heures (DATETIME) stockees en UTC. L'application ouvre chaque
--    connexion avec :  SET time_zone = '+00:00';
--    service_date (DATE) et departure_time (TIME) sont en heure locale de
--    l'entreprise (companies.timezone).
--  * weekday : norme ISO, 1 = lundi ... 7 = dimanche.
--  * Les controles de conflits d'affectation sont dans triggers.sql.
-- =============================================================================

CREATE DATABASE IF NOT EXISTS transport_saas
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE transport_saas;

SET NAMES utf8mb4;

-- =============================================================================
--  A. REFERENTIELS, PLATEFORME ET ACCES
-- =============================================================================

CREATE TABLE payment_methods (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code      VARCHAR(30)  NOT NULL,
  name      VARCHAR(100) NOT NULL,
  is_active TINYINT   NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_methods_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE plans (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code          VARCHAR(50)   NOT NULL,
  name          VARCHAR(100)  NOT NULL,
  price_monthly DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  price_yearly  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  currency      CHAR(3)       NOT NULL,
  max_buses     INT UNSIGNED  NULL COMMENT 'NULL = illimite',
  max_drivers   INT UNSIGNED  NULL COMMENT 'NULL = illimite',
  max_users     INT UNSIGNED  NULL COMMENT 'NULL = illimite',
  is_active     TINYINT    NOT NULL DEFAULT 1,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at    DATETIME      NULL,
  deleted_by    BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_plans_code (code),
  CONSTRAINT ck_plans_prices CHECK (price_monthly >= 0 AND price_yearly >= 0),
  CONSTRAINT ck_plans_limits CHECK (
        (max_buses   IS NULL OR max_buses   > 0)
    AND (max_drivers IS NULL OR max_drivers > 0)
    AND (max_users   IS NULL OR max_users   > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
  id    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code  VARCHAR(50)  NOT NULL,
  name  VARCHAR(100) NOT NULL,
  scope ENUM('platform','company') NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_roles_code (code),
  UNIQUE KEY uq_roles_id_scope (id, scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(80)  NOT NULL,
  description VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
  role_id       BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_role_permissions_role       FOREIGN KEY (role_id)       REFERENCES roles (id),
  CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE companies (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                VARCHAR(150) NOT NULL,
  legal_name          VARCHAR(200) NULL,
  registration_no     VARCHAR(60)  NULL,
  tax_id              VARCHAR(60)  NULL,
  email               VARCHAR(190) NOT NULL,
  phone               VARCHAR(30)  NULL,
  address             VARCHAR(255) NULL,
  city                VARCHAR(100) NULL,
  country             CHAR(2)      NULL COMMENT 'ISO 3166-1 alpha-2',
  timezone            VARCHAR(64)  NOT NULL DEFAULT 'UTC',
  currency            CHAR(3)      NOT NULL COMMENT 'ISO 4217',
  locale              VARCHAR(10)  NOT NULL DEFAULT 'fr',
  bus_turnaround_min  SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'delai minimal entre 2 departs d''un meme bus',
  driver_min_rest_min SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'repos minimal entre 2 departs d''un meme chauffeur',
  status              ENUM('pending','active','suspended','closed') NOT NULL DEFAULT 'pending',
  activated_at        DATETIME     NULL,
  suspended_at        DATETIME     NULL,
  suspension_reason   VARCHAR(500) NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at          DATETIME     NULL,
  deleted_by          BIGINT UNSIGNED NULL,
  registration_key    VARCHAR(60) GENERATED ALWAYS AS (IF(deleted_at IS NULL, registration_no, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_companies_registration (registration_key),
  KEY ix_companies_status (status),
  CONSTRAINT ck_companies_suspended CHECK (status <> 'suspended' OR suspended_at IS NOT NULL),
  CONSTRAINT ck_companies_delays    CHECK (bus_turnaround_min >= 0 AND driver_min_rest_min >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id    BIGINT UNSIGNED NULL COMMENT 'NULL = personnel de la plateforme',
  user_type     ENUM('platform','company') NOT NULL,
  email         VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  first_name    VARCHAR(80)  NOT NULL,
  last_name     VARCHAR(80)  NOT NULL,
  phone         VARCHAR(30)  NULL,
  status        ENUM('pending','active','disabled') NOT NULL DEFAULT 'pending',
  failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until  DATETIME     NULL,
  last_login_at DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at    DATETIME     NULL,
  deleted_by    BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),                -- global, comptes supprimes inclus
  UNIQUE KEY uq_users_company_id (company_id, id),  -- cible des FK composites
  UNIQUE KEY uq_users_id_type (id, user_type),      -- cible de user_roles
  CONSTRAINT fk_users_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_users_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id),
  CONSTRAINT ck_users_type_company CHECK (
       (user_type = 'platform' AND company_id IS NULL)
    OR (user_type = 'company'  AND company_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FK circulaires : companies et plans referencent users (deleted_by)
ALTER TABLE companies
  ADD CONSTRAINT fk_companies_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id);
ALTER TABLE plans
  ADD CONSTRAINT fk_plans_deleted_by FOREIGN KEY (deleted_by) REFERENCES users (id);

-- Un seul role par utilisateur en V1 (uq_user_roles_single).
-- Passage au multi-roles : supprimer cet index, rien d'autre.
CREATE TABLE user_roles (
  user_id     BIGINT UNSIGNED NOT NULL,
  role_id     BIGINT UNSIGNED NOT NULL,
  scope       ENUM('platform','company') NOT NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, role_id),
  UNIQUE KEY uq_user_roles_single (user_id),
  KEY ix_user_roles_role (role_id),
  -- la portee du role doit etre egale au type de l'utilisateur
  CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id, scope) REFERENCES users (id, user_type),
  CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id, scope) REFERENCES roles (id, scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE subscriptions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id    BIGINT UNSIGNED NOT NULL,
  plan_id       BIGINT UNSIGNED NOT NULL,
  status        ENUM('trial','active','past_due','cancelled','expired') NOT NULL DEFAULT 'trial',
  billing_cycle ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly',
  trial_ends_at DATETIME NULL,
  starts_at     DATETIME NOT NULL,
  ends_at       DATETIME NULL,
  cancelled_at  DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  -- une seule souscription "ouverte" par entreprise
  open_key      BIGINT UNSIGNED GENERATED ALWAYS AS
                (IF(status IN ('trial','active','past_due'), company_id, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscriptions_company_id (company_id, id),
  UNIQUE KEY uq_subscriptions_open (open_key),
  KEY ix_subscriptions_plan (plan_id),
  CONSTRAINT fk_subscriptions_company FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_subscriptions_plan    FOREIGN KEY (plan_id)    REFERENCES plans (id),
  CONSTRAINT ck_subscriptions_dates   CHECK (ends_at IS NULL OR ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jamais supprimee : annulation par statut (verrouille par triggers.sql)
CREATE TABLE subscription_payments (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id        BIGINT UNSIGNED NOT NULL,
  subscription_id   BIGINT UNSIGNED NOT NULL,
  payment_method_id BIGINT UNSIGNED NOT NULL,
  amount            DECIMAL(12,2) NOT NULL,
  currency          CHAR(3)       NOT NULL,
  reference         VARCHAR(100)  NULL,
  status            ENUM('pending','paid','failed','refunded') NOT NULL DEFAULT 'pending',
  paid_at           DATETIME      NULL,
  created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_subpay_subscription (company_id, subscription_id),
  KEY ix_subpay_method (payment_method_id),
  CONSTRAINT fk_subpay_company      FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_subpay_subscription FOREIGN KEY (company_id, subscription_id)
                                    REFERENCES subscriptions (company_id, id),
  CONSTRAINT fk_subpay_method       FOREIGN KEY (payment_method_id) REFERENCES payment_methods (id),
  CONSTRAINT ck_subpay_amount       CHECK (amount > 0),
  CONSTRAINT ck_subpay_paid         CHECK (status <> 'paid' OR paid_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal d'audit : ajout seul (UPDATE/DELETE interdits par triggers.sql).
-- FK simples volontairement : le journal ne doit jamais bloquer une ecriture.
CREATE TABLE audit_logs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id  BIGINT UNSIGNED NULL COMMENT 'NULL = evenement de plateforme',
  user_id     BIGINT UNSIGNED NULL,
  action      VARCHAR(80)  NOT NULL,
  entity_type VARCHAR(60)  NULL,
  entity_id   BIGINT UNSIGNED NULL COMMENT 'polymorphe, sans FK',
  old_values  JSON NULL,
  new_values  JSON NULL,
  ip_address  VARCHAR(45)  NULL,
  user_agent  VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_audit_company_date (company_id, created_at),
  KEY ix_audit_user (user_id),
  KEY ix_audit_entity (entity_type, entity_id),
  KEY ix_audit_action (action, created_at),
  CONSTRAINT fk_audit_company FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_audit_user    FOREIGN KEY (user_id)    REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  B. PARC, CHAUFFEURS ET RESEAU
-- =============================================================================

CREATE TABLE buses (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id       BIGINT UNSIGNED NOT NULL,
  plate_number     VARCHAR(20) NOT NULL,
  fleet_number     VARCHAR(30) NULL,
  brand            VARCHAR(60) NULL,
  model            VARCHAR(60) NULL,
  manufacture_year SMALLINT UNSIGNED NULL,
  seats            SMALLINT UNSIGNED NOT NULL,
  fuel_type        ENUM('diesel','petrol','gas','electric','hybrid','other') NOT NULL DEFAULT 'diesel',
  mileage_km       INT UNSIGNED NOT NULL DEFAULT 0,
  status           ENUM('active','maintenance','out_of_service','sold') NOT NULL DEFAULT 'active',
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at       DATETIME NULL,
  deleted_by       BIGINT UNSIGNED NULL,
  plate_key        VARCHAR(20) GENERATED ALWAYS AS (IF(deleted_at IS NULL, plate_number, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_buses_company_id (company_id, id),
  UNIQUE KEY uq_buses_plate (company_id, plate_key),
  KEY ix_buses_status (company_id, status),
  CONSTRAINT fk_buses_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_buses_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_buses_seats   CHECK (seats > 0),
  CONSTRAINT ck_buses_year    CHECK (manufacture_year IS NULL OR manufacture_year BETWEEN 1950 AND 2100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE drivers (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id         BIGINT UNSIGNED NOT NULL,
  user_id            BIGINT UNSIGNED NULL COMMENT 'compte de connexion optionnel',
  first_name         VARCHAR(80) NOT NULL,
  last_name          VARCHAR(80) NOT NULL,
  phone              VARCHAR(30) NULL,
  license_number     VARCHAR(40) NOT NULL,
  license_category   VARCHAR(10) NULL,
  license_expires_on DATE NOT NULL,
  hired_on           DATE NULL,
  status             ENUM('active','on_leave','suspended','left') NOT NULL DEFAULT 'active',
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at         DATETIME NULL,
  deleted_by         BIGINT UNSIGNED NULL,
  license_key        VARCHAR(40) GENERATED ALWAYS AS (IF(deleted_at IS NULL, license_number, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_drivers_company_id (company_id, id),
  UNIQUE KEY uq_drivers_license (company_id, license_key),
  UNIQUE KEY uq_drivers_user (user_id),
  CONSTRAINT fk_drivers_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_drivers_user       FOREIGN KEY (company_id, user_id)    REFERENCES users (company_id, id),
  CONSTRAINT fk_drivers_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE driver_absences (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id   BIGINT UNSIGNED NOT NULL,
  driver_id    BIGINT UNSIGNED NOT NULL,
  absence_type ENUM('leave','sick','training','other') NOT NULL DEFAULT 'leave',
  starts_at    DATETIME NOT NULL,
  ends_at      DATETIME NOT NULL,
  notes        VARCHAR(500) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at   DATETIME NULL,
  deleted_by   BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_driver_absences_company_id (company_id, id),
  KEY ix_driver_absences_period (company_id, driver_id, starts_at, ends_at),
  CONSTRAINT fk_driver_absences_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_driver_absences_driver     FOREIGN KEY (company_id, driver_id)  REFERENCES drivers (company_id, id),
  CONSTRAINT fk_driver_absences_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_driver_absences_period     CHECK (ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stops (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id BIGINT UNSIGNED NOT NULL,
  name       VARCHAR(120) NOT NULL,
  city       VARCHAR(80)  NOT NULL,
  address    VARCHAR(255) NULL,
  latitude   DECIMAL(9,6) NULL,
  longitude  DECIMAL(9,6) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by BIGINT UNSIGNED NULL,
  stop_key   VARCHAR(201) GENERATED ALWAYS AS (IF(deleted_at IS NULL, CONCAT(name, '|', city), NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stops_company_id (company_id, id),
  UNIQUE KEY uq_stops_name_city (company_id, stop_key),
  CONSTRAINT fk_stops_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_stops_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_stops_latitude   CHECK (latitude  IS NULL OR latitude  BETWEEN  -90 AND  90),
  CONSTRAINT ck_stops_longitude  CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE routes (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id   BIGINT UNSIGNED NOT NULL,
  code         VARCHAR(30)  NOT NULL,
  name         VARCHAR(150) NOT NULL,
  distance_km  DECIMAL(8,2) NOT NULL,
  duration_min SMALLINT UNSIGNED NOT NULL,
  status       ENUM('draft','active','inactive') NOT NULL DEFAULT 'draft',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at   DATETIME NULL,
  deleted_by   BIGINT UNSIGNED NULL,
  code_key     VARCHAR(30) GENERATED ALWAYS AS (IF(deleted_at IS NULL, code, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_routes_company_id (company_id, id),
  UNIQUE KEY uq_routes_code (company_id, code_key),
  CONSTRAINT fk_routes_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_routes_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_routes_metrics    CHECK (distance_km > 0 AND duration_min > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Itineraire = arrets ordonnes d'une ligne (un arret peut figurer 2 fois : boucle)
CREATE TABLE route_stops (
  company_id             BIGINT UNSIGNED NOT NULL,
  route_id               BIGINT UNSIGNED NOT NULL,
  stop_order             SMALLINT UNSIGNED NOT NULL,
  stop_id                BIGINT UNSIGNED NOT NULL,
  offset_minutes         SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'delai depuis le depart',
  distance_from_start_km DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (route_id, stop_order),
  KEY ix_route_stops_stop (company_id, stop_id),
  CONSTRAINT fk_route_stops_company FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_route_stops_route   FOREIGN KEY (company_id, route_id) REFERENCES routes (company_id, id),
  CONSTRAINT fk_route_stops_stop    FOREIGN KEY (company_id, stop_id)  REFERENCES stops (company_id, id),
  CONSTRAINT ck_route_stops_values  CHECK (stop_order >= 1 AND distance_from_start_km >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  C. PLANNINGS, DEPARTS ET AFFECTATIONS
-- =============================================================================

CREATE TABLE services (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id     BIGINT UNSIGNED NOT NULL,
  route_id       BIGINT UNSIGNED NOT NULL,
  name           VARCHAR(120) NOT NULL,
  departure_time TIME NOT NULL COMMENT 'heure locale de l''entreprise',
  valid_from     DATE NOT NULL,
  valid_to       DATE NULL,
  is_active      TINYINT NOT NULL DEFAULT 1,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at     DATETIME NULL,
  deleted_by     BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_services_company_id (company_id, id),
  UNIQUE KEY uq_services_company_id_route (company_id, id, route_id),
  KEY ix_services_route (company_id, route_id),
  CONSTRAINT fk_services_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_services_route      FOREIGN KEY (company_id, route_id)    REFERENCES routes (company_id, id),
  CONSTRAINT fk_services_deleted_by FOREIGN KEY (company_id, deleted_by)  REFERENCES users (company_id, id),
  CONSTRAINT ck_services_validity   CHECK (valid_to IS NULL OR valid_to >= valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE service_days (
  company_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  weekday    TINYINT UNSIGNED NOT NULL COMMENT '1 = lundi ... 7 = dimanche',
  PRIMARY KEY (service_id, weekday),
  CONSTRAINT fk_service_days_company FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_service_days_service FOREIGN KEY (company_id, service_id) REFERENCES services (company_id, id),
  CONSTRAINT ck_service_days_weekday CHECK (weekday BETWEEN 1 AND 7)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE departures (
  id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id             BIGINT UNSIGNED NOT NULL,
  route_id               BIGINT UNSIGNED NOT NULL,
  service_id             BIGINT UNSIGNED NULL COMMENT 'NULL = depart ponctuel',
  bus_id                 BIGINT UNSIGNED NULL COMMENT 'NULL = pas encore affecte',
  service_date           DATE NOT NULL COMMENT 'jour d''exploitation (heure locale)',
  scheduled_departure_at DATETIME NOT NULL,
  scheduled_arrival_at   DATETIME NOT NULL,
  actual_departure_at    DATETIME NULL,
  actual_arrival_at      DATETIME NULL,
  passengers_count       SMALLINT UNSIGNED NULL,
  status                 ENUM('planned','assigned','in_progress','completed','cancelled') NOT NULL DEFAULT 'planned',
  notes                  VARCHAR(1000) NULL,
  created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at             DATETIME NULL,
  deleted_by             BIGINT UNSIGNED NULL,
  -- pas de double generation d'un meme service pour un meme jour
  service_key            BIGINT UNSIGNED GENERATED ALWAYS AS
                         (IF(deleted_at IS NULL, service_id, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_departures_company_id (company_id, id),
  UNIQUE KEY uq_departures_service_day (service_key, service_date),
  KEY ix_departures_bus_period (company_id, bus_id, scheduled_departure_at, scheduled_arrival_at),
  KEY ix_departures_day (company_id, service_date),
  KEY ix_departures_status (company_id, status, scheduled_departure_at),
  KEY ix_departures_route (company_id, route_id),
  CONSTRAINT fk_departures_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_departures_route      FOREIGN KEY (company_id, route_id)   REFERENCES routes (company_id, id),
  -- le service reference doit appartenir a la meme ligne que le depart
  CONSTRAINT fk_departures_service    FOREIGN KEY (company_id, service_id, route_id)
                                      REFERENCES services (company_id, id, route_id),
  CONSTRAINT fk_departures_bus        FOREIGN KEY (company_id, bus_id)     REFERENCES buses (company_id, id),
  CONSTRAINT fk_departures_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_departures_schedule   CHECK (scheduled_arrival_at > scheduled_departure_at),
  CONSTRAINT ck_departures_actual     CHECK (actual_arrival_at IS NULL OR actual_departure_at IS NULL
                                             OR actual_arrival_at >= actual_departure_at),
  CONSTRAINT ck_departures_bus_needed CHECK (status NOT IN ('assigned','in_progress','completed')
                                             OR bus_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE departure_drivers (
  company_id   BIGINT UNSIGNED NOT NULL,
  departure_id BIGINT UNSIGNED NOT NULL,
  driver_id    BIGINT UNSIGNED NOT NULL,
  duty         ENUM('primary','relief') NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- au plus un chauffeur principal par depart
  primary_key_ BIGINT UNSIGNED GENERATED ALWAYS AS (IF(duty = 'primary', departure_id, NULL)) VIRTUAL,
  PRIMARY KEY (departure_id, driver_id),
  UNIQUE KEY uq_departure_drivers_primary (primary_key_),
  KEY ix_departure_drivers_driver (company_id, driver_id),
  CONSTRAINT fk_departure_drivers_company   FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_departure_drivers_departure FOREIGN KEY (company_id, departure_id)
                                            REFERENCES departures (company_id, id),
  CONSTRAINT fk_departure_drivers_driver    FOREIGN KEY (company_id, driver_id)
                                            REFERENCES drivers (company_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE incidents (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id   BIGINT UNSIGNED NOT NULL,
  departure_id BIGINT UNSIGNED NULL,
  bus_id       BIGINT UNSIGNED NULL,
  driver_id    BIGINT UNSIGNED NULL,
  reported_by  BIGINT UNSIGNED NOT NULL,
  type         ENUM('breakdown','accident','delay','passenger','traffic','other') NOT NULL DEFAULT 'other',
  severity     ENUM('minor','major','critical') NOT NULL DEFAULT 'minor',
  occurred_at  DATETIME NOT NULL,
  description  TEXT NOT NULL,
  status       ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
  resolved_at  DATETIME NULL,
  resolution   TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at   DATETIME NULL,
  deleted_by   BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_incidents_company_id (company_id, id),
  KEY ix_incidents_status (company_id, status, occurred_at),
  KEY ix_incidents_departure (company_id, departure_id),
  KEY ix_incidents_bus (company_id, bus_id),
  KEY ix_incidents_driver (company_id, driver_id),
  CONSTRAINT fk_incidents_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_incidents_departure  FOREIGN KEY (company_id, departure_id) REFERENCES departures (company_id, id),
  CONSTRAINT fk_incidents_bus        FOREIGN KEY (company_id, bus_id)       REFERENCES buses (company_id, id),
  CONSTRAINT fk_incidents_driver     FOREIGN KEY (company_id, driver_id)    REFERENCES drivers (company_id, id),
  CONSTRAINT fk_incidents_reporter   FOREIGN KEY (company_id, reported_by)  REFERENCES users (company_id, id),
  CONSTRAINT fk_incidents_deleted_by FOREIGN KEY (company_id, deleted_by)   REFERENCES users (company_id, id),
  CONSTRAINT ck_incidents_link       CHECK (departure_id IS NOT NULL OR bus_id IS NOT NULL OR driver_id IS NOT NULL),
  CONSTRAINT ck_incidents_resolved   CHECK (status NOT IN ('resolved','closed') OR resolved_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  D. CONFORMITE
-- =============================================================================

CREATE TABLE insurance_policies (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id     BIGINT UNSIGNED NOT NULL,
  bus_id         BIGINT UNSIGNED NOT NULL,
  insurer        VARCHAR(120) NOT NULL,
  policy_number  VARCHAR(60)  NOT NULL,
  starts_on      DATE NOT NULL,
  expires_on     DATE NOT NULL,
  premium_amount DECIMAL(12,2) NULL,
  status         ENUM('active','expired','cancelled') NOT NULL DEFAULT 'active',
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at     DATETIME NULL,
  deleted_by     BIGINT UNSIGNED NULL,
  policy_key     VARCHAR(60) GENERATED ALWAYS AS (IF(deleted_at IS NULL, policy_number, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_insurance_company_id (company_id, id),
  UNIQUE KEY uq_insurance_policy (company_id, policy_key),
  KEY ix_insurance_bus_expiry (company_id, bus_id, expires_on),
  CONSTRAINT fk_insurance_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_insurance_bus        FOREIGN KEY (company_id, bus_id)     REFERENCES buses (company_id, id),
  CONSTRAINT fk_insurance_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_insurance_period     CHECK (expires_on > starts_on),
  CONSTRAINT ck_insurance_premium    CHECK (premium_amount IS NULL OR premium_amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE technical_inspections (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id   BIGINT UNSIGNED NOT NULL,
  bus_id       BIGINT UNSIGNED NOT NULL,
  inspected_on DATE NOT NULL,
  next_due_on  DATE NOT NULL,
  result       ENUM('passed','passed_with_remarks','failed') NOT NULL,
  center       VARCHAR(150) NULL,
  cost         DECIMAL(12,2) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at   DATETIME NULL,
  deleted_by   BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inspections_company_id (company_id, id),
  KEY ix_inspections_bus_due (company_id, bus_id, next_due_on),
  CONSTRAINT fk_inspections_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_inspections_bus        FOREIGN KEY (company_id, bus_id)     REFERENCES buses (company_id, id),
  CONSTRAINT fk_inspections_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id),
  CONSTRAINT ck_inspections_dates      CHECK (next_due_on > inspected_on),
  CONSTRAINT ck_inspections_cost       CHECK (cost IS NULL OR cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  E. FINANCES (avant maintenance et carburant, qui referencent transactions)
-- =============================================================================

CREATE TABLE transaction_categories (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id BIGINT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,
  type       ENUM('income','expense') NOT NULL,
  is_system  TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  deleted_by BIGINT UNSIGNED NULL,
  name_key   VARCHAR(100) GENERATED ALWAYS AS (IF(deleted_at IS NULL, name, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tx_categories_company_id (company_id, id),
  UNIQUE KEY uq_tx_categories_company_id_type (company_id, id, type),
  UNIQUE KEY uq_tx_categories_name (company_id, type, name_key),
  CONSTRAINT fk_tx_categories_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_tx_categories_deleted_by FOREIGN KEY (company_id, deleted_by) REFERENCES users (company_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE transactions (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id        BIGINT UNSIGNED NOT NULL,
  category_id       BIGINT UNSIGNED NOT NULL,
  type              ENUM('income','expense') NOT NULL,
  payment_method_id BIGINT UNSIGNED NOT NULL,
  created_by        BIGINT UNSIGNED NOT NULL,
  amount            DECIMAL(12,2) NOT NULL COMMENT 'toujours positif : le signe est porte par type',
  transaction_date  DATE NOT NULL,
  description       VARCHAR(500) NULL,
  reference         VARCHAR(100) NULL,
  bus_id            BIGINT UNSIGNED NULL,
  route_id          BIGINT UNSIGNED NULL,
  departure_id      BIGINT UNSIGNED NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at        DATETIME NULL,
  deleted_by        BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_transactions_company_id (company_id, id),
  KEY ix_transactions_date (company_id, transaction_date),
  KEY ix_transactions_category (company_id, category_id, type),
  KEY ix_transactions_method (payment_method_id),
  KEY ix_transactions_bus (company_id, bus_id),
  KEY ix_transactions_route (company_id, route_id),
  KEY ix_transactions_departure (company_id, departure_id),
  CONSTRAINT fk_transactions_company    FOREIGN KEY (company_id) REFERENCES companies (id),
  -- le type de la transaction doit etre celui de sa categorie
  CONSTRAINT fk_transactions_category   FOREIGN KEY (company_id, category_id, type)
                                        REFERENCES transaction_categories (company_id, id, type),
  CONSTRAINT fk_transactions_method     FOREIGN KEY (payment_method_id) REFERENCES payment_methods (id),
  CONSTRAINT fk_transactions_creator    FOREIGN KEY (company_id, created_by)   REFERENCES users (company_id, id),
  CONSTRAINT fk_transactions_bus        FOREIGN KEY (company_id, bus_id)       REFERENCES buses (company_id, id),
  CONSTRAINT fk_transactions_route      FOREIGN KEY (company_id, route_id)     REFERENCES routes (company_id, id),
  CONSTRAINT fk_transactions_departure  FOREIGN KEY (company_id, departure_id) REFERENCES departures (company_id, id),
  CONSTRAINT fk_transactions_deleted_by FOREIGN KEY (company_id, deleted_by)   REFERENCES users (company_id, id),
  CONSTRAINT ck_transactions_amount     CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  F. MAINTENANCE ET CARBURANT
-- =============================================================================

CREATE TABLE maintenance_records (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id       BIGINT UNSIGNED NOT NULL,
  bus_id           BIGINT UNSIGNED NOT NULL,
  transaction_id   BIGINT UNSIGNED NULL COMMENT 'depense generee (type expense, regle applicative)',
  maintenance_type ENUM('preventive','corrective') NOT NULL,
  description      VARCHAR(1000) NULL,
  starts_at        DATETIME NOT NULL,
  ends_at          DATETIME NULL,
  blocks_bus       TINYINT NOT NULL DEFAULT 0 COMMENT '1 = bus indisponible pendant la periode',
  mileage_km       INT UNSIGNED NULL,
  supplier         VARCHAR(150) NULL,
  cost             DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  status           ENUM('planned','in_progress','done','cancelled') NOT NULL DEFAULT 'planned',
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at       DATETIME NULL,
  deleted_by       BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_maintenance_company_id (company_id, id),
  UNIQUE KEY uq_maintenance_transaction (transaction_id),
  KEY ix_maintenance_bus_period (company_id, bus_id, starts_at, ends_at),
  CONSTRAINT fk_maintenance_company     FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_maintenance_bus         FOREIGN KEY (company_id, bus_id)         REFERENCES buses (company_id, id),
  CONSTRAINT fk_maintenance_transaction FOREIGN KEY (company_id, transaction_id) REFERENCES transactions (company_id, id),
  CONSTRAINT fk_maintenance_deleted_by  FOREIGN KEY (company_id, deleted_by)     REFERENCES users (company_id, id),
  CONSTRAINT ck_maintenance_period      CHECK (ends_at IS NULL OR ends_at >= starts_at),
  CONSTRAINT ck_maintenance_cost        CHECK (cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fuel_logs (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id     BIGINT UNSIGNED NOT NULL,
  bus_id         BIGINT UNSIGNED NOT NULL,
  driver_id      BIGINT UNSIGNED NULL,
  transaction_id BIGINT UNSIGNED NULL COMMENT 'depense generee (type expense, regle applicative)',
  filled_at      DATETIME NOT NULL,
  liters         DECIMAL(10,2) NOT NULL,
  unit_price     DECIMAL(10,3) NOT NULL,
  total_amount   DECIMAL(12,2) NOT NULL,
  mileage_km     INT UNSIGNED NULL,
  station        VARCHAR(150) NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at     DATETIME NULL,
  deleted_by     BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fuel_logs_company_id (company_id, id),
  UNIQUE KEY uq_fuel_logs_transaction (transaction_id),
  KEY ix_fuel_logs_bus_date (company_id, bus_id, filled_at),
  KEY ix_fuel_logs_driver (company_id, driver_id),
  CONSTRAINT fk_fuel_logs_company     FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_fuel_logs_bus         FOREIGN KEY (company_id, bus_id)         REFERENCES buses (company_id, id),
  CONSTRAINT fk_fuel_logs_driver      FOREIGN KEY (company_id, driver_id)      REFERENCES drivers (company_id, id),
  CONSTRAINT fk_fuel_logs_transaction FOREIGN KEY (company_id, transaction_id) REFERENCES transactions (company_id, id),
  CONSTRAINT fk_fuel_logs_deleted_by  FOREIGN KEY (company_id, deleted_by)     REFERENCES users (company_id, id),
  CONSTRAINT ck_fuel_logs_values      CHECK (liters > 0 AND unit_price >= 0 AND total_amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
--  G. DOCUMENTS : exactement une cible, dans la meme entreprise
-- =============================================================================

CREATE TABLE documents (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id     BIGINT UNSIGNED NOT NULL,
  uploaded_by    BIGINT UNSIGNED NOT NULL,
  target_type    ENUM('company','bus','driver','policy','inspection','incident','maintenance') NOT NULL,
  bus_id         BIGINT UNSIGNED NULL,
  driver_id      BIGINT UNSIGNED NULL,
  policy_id      BIGINT UNSIGNED NULL,
  inspection_id  BIGINT UNSIGNED NULL,
  incident_id    BIGINT UNSIGNED NULL,
  maintenance_id BIGINT UNSIGNED NULL,
  doc_type       VARCHAR(50)  NOT NULL,
  original_name  VARCHAR(255) NOT NULL,
  stored_name    VARCHAR(100) NOT NULL COMMENT 'nom aleatoire, fichier hors du dossier public',
  mime_type      VARCHAR(100) NOT NULL,
  size_bytes     BIGINT UNSIGNED NOT NULL,
  sha256         CHAR(64) NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at     DATETIME NULL,
  deleted_by     BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_documents_company_id (company_id, id),
  UNIQUE KEY uq_documents_stored_name (stored_name),
  KEY ix_documents_bus (company_id, bus_id),
  KEY ix_documents_driver (company_id, driver_id),
  KEY ix_documents_policy (company_id, policy_id),
  KEY ix_documents_inspection (company_id, inspection_id),
  KEY ix_documents_incident (company_id, incident_id),
  KEY ix_documents_maintenance (company_id, maintenance_id),
  CONSTRAINT fk_documents_company     FOREIGN KEY (company_id) REFERENCES companies (id),
  CONSTRAINT fk_documents_uploader    FOREIGN KEY (company_id, uploaded_by)    REFERENCES users (company_id, id),
  CONSTRAINT fk_documents_bus         FOREIGN KEY (company_id, bus_id)         REFERENCES buses (company_id, id),
  CONSTRAINT fk_documents_driver      FOREIGN KEY (company_id, driver_id)      REFERENCES drivers (company_id, id),
  CONSTRAINT fk_documents_policy      FOREIGN KEY (company_id, policy_id)      REFERENCES insurance_policies (company_id, id),
  CONSTRAINT fk_documents_inspection  FOREIGN KEY (company_id, inspection_id)  REFERENCES technical_inspections (company_id, id),
  CONSTRAINT fk_documents_incident    FOREIGN KEY (company_id, incident_id)    REFERENCES incidents (company_id, id),
  CONSTRAINT fk_documents_maintenance FOREIGN KEY (company_id, maintenance_id) REFERENCES maintenance_records (company_id, id),
  CONSTRAINT fk_documents_deleted_by  FOREIGN KEY (company_id, deleted_by)     REFERENCES users (company_id, id),
  CONSTRAINT ck_documents_size        CHECK (size_bytes > 0),
  -- exactement une cible : la FK correspondant a target_type est la seule renseignee
  CONSTRAINT ck_documents_one_target  CHECK (
       (target_type = 'company'     AND bus_id IS NULL     AND driver_id IS NULL AND policy_id IS NULL
                                    AND inspection_id IS NULL AND incident_id IS NULL AND maintenance_id IS NULL)
    OR (target_type = 'bus'         AND bus_id IS NOT NULL AND driver_id IS NULL AND policy_id IS NULL
                                    AND inspection_id IS NULL AND incident_id IS NULL AND maintenance_id IS NULL)
    OR (target_type = 'driver'      AND driver_id IS NOT NULL AND bus_id IS NULL AND policy_id IS NULL
                                    AND inspection_id IS NULL AND incident_id IS NULL AND maintenance_id IS NULL)
    OR (target_type = 'policy'      AND policy_id IS NOT NULL AND bus_id IS NULL AND driver_id IS NULL
                                    AND inspection_id IS NULL AND incident_id IS NULL AND maintenance_id IS NULL)
    OR (target_type = 'inspection'  AND inspection_id IS NOT NULL AND bus_id IS NULL AND driver_id IS NULL
                                    AND policy_id IS NULL AND incident_id IS NULL AND maintenance_id IS NULL)
    OR (target_type = 'incident'    AND incident_id IS NOT NULL AND bus_id IS NULL AND driver_id IS NULL
                                    AND policy_id IS NULL AND inspection_id IS NULL AND maintenance_id IS NULL)
    OR (target_type = 'maintenance' AND maintenance_id IS NOT NULL AND bus_id IS NULL AND driver_id IS NULL
                                    AND policy_id IS NULL AND inspection_id IS NULL AND incident_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fin de schema.sql
