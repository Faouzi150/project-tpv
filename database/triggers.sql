-- =============================================================================
--  SaaS multi-entreprises de transport par autobus : TRIGGERS (version 1.0)
--  A executer APRES schema.sql.  MySQL 8.0.16 ou plus.
-- -----------------------------------------------------------------------------
--  Role : filet de securite en base. La logique principale reste dans le
--  service applicatif d'affectation (transaction unique, memes regles) ; ces
--  triggers garantissent qu'aucun chemin d'ecriture ne peut les contourner.
--
--  Codes d'erreur (SQLSTATE 45000) a traduire cote PHP via $e->errorInfo[1] :
--    51001 AUDIT_LOG_IMMUTABLE         51002 PAYMENT_NOT_DELETABLE
--    51010 BUS_NOT_AVAILABLE           51011 BUS_OVERLAP
--    51012 BUS_IN_MAINTENANCE
--    51020 DRIVER_NOT_AVAILABLE        51021 DRIVER_OVERLAP
--    51022 DRIVER_ABSENT
--    51030 PRIMARY_DRIVER_REQUIRED     51031 PRIMARY_DRIVER_LOCKED
--    51032 DEPARTURE_COMPLETED_LOCKED
--
--  Concurrence (limite propre a MySQL) : un trigger ne peut pas faire de lecture
--  verrouillante (FOR UPDATE) sur la table qu'il protege (erreur 1442), et sa
--  lecture simple ne voit pas un depart insere en parallele mais pas encore
--  valide. Les triggers attrapent donc tout conflit SEQUENTIEL, quel que soit
--  le chemin d'ecriture, mais ne suffisent pas contre deux ecritures
--  SIMULTANEES. Le service d'affectation doit suivre ce protocole :
--    START TRANSACTION;
--    CALL sp_assert_bus_available(company, depart_ou_NULL, bus, debut, fin, 1);
--    CALL sp_assert_driver_available(company, depart, chauffeur, debut, fin, 1);  -- par chauffeur
--    ... INSERT / UPDATE du depart et de departure_drivers (les triggers revalident) ...
--    COMMIT;
--  Avec p_locking = 1, la procedure verrouille la ligne du bus (ou du chauffeur)
--  puis fait une lecture verrouillante des departs : la 2e session attend la
--  fin de la 1re, voit son depart valide et recoit l'erreur de conflit.
--  En cas de deadlock (erreur 1213), relancer la transaction.
--
--  Import : ce fichier utilise DELIMITER. Dans phpMyAdmin, l'import le gere ;
--  en ligne de commande :  mysql -u root -p transport_saas < triggers.sql
--
--  Regles volontairement laissees au service applicatif (pas de trigger) :
--  assurance et controle technique valides, permis valide a la date du depart,
--  duree de conduite journaliere, capacite (passagers <= places), absence
--  creee apres coup (les departs touches sont listes, jamais desaffectes).
-- =============================================================================

USE transport_saas;

DELIMITER $$

-- -----------------------------------------------------------------------------
--  1. Tables en ajout seul
-- -----------------------------------------------------------------------------

CREATE TRIGGER trg_audit_logs_bu BEFORE UPDATE ON audit_logs FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'AUDIT_LOG_IMMUTABLE', MYSQL_ERRNO = 51001;
END$$

CREATE TRIGGER trg_audit_logs_bd BEFORE DELETE ON audit_logs FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'AUDIT_LOG_IMMUTABLE', MYSQL_ERRNO = 51001;
END$$

CREATE TRIGGER trg_subscription_payments_bd BEFORE DELETE ON subscription_payments FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PAYMENT_NOT_DELETABLE', MYSQL_ERRNO = 51002;
END$$

-- -----------------------------------------------------------------------------
--  2. Procedures de controle
-- -----------------------------------------------------------------------------

-- Le bus peut-il effectuer le depart [p_start, p_end] ?
CREATE PROCEDURE sp_assert_bus_available(
  IN p_company   BIGINT UNSIGNED,
  IN p_departure BIGINT UNSIGNED,   -- NULL ou 0 pour un depart en cours de creation
  IN p_bus       BIGINT UNSIGNED,
  IN p_start     DATETIME,
  IN p_end       DATETIME,
  IN p_locking   TINYINT)           -- 1 = lecture verrouillante (service), 0 = triggers
BEGIN
  DECLARE v_gap    INT DEFAULT 0;
  DECLARE v_status VARCHAR(20) DEFAULT NULL;
  DECLARE v_n      INT DEFAULT 0;

  SELECT COALESCE(MAX(bus_turnaround_min), 0) INTO v_gap
    FROM companies WHERE id = p_company;

  -- verrou du bus : serialise les affectations concurrentes du meme bus
  SELECT MAX(IF(deleted_at IS NULL, status, 'deleted')) INTO v_status
    FROM buses WHERE company_id = p_company AND id = p_bus FOR UPDATE;

  IF v_status IS NOT NULL AND v_status <> 'active' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'BUS_NOT_AVAILABLE', MYSQL_ERRNO = 51010;
  END IF;

  IF p_locking = 1 THEN
    SELECT COUNT(*) INTO v_n
      FROM departures
     WHERE company_id = p_company
       AND bus_id = p_bus
       AND id <> IFNULL(p_departure, 0)
       AND status <> 'cancelled'
       AND deleted_at IS NULL
       AND scheduled_departure_at < DATE_ADD(p_end, INTERVAL v_gap MINUTE)
       AND DATE_ADD(scheduled_arrival_at, INTERVAL v_gap MINUTE) > p_start
       FOR UPDATE;
  ELSE
    SELECT COUNT(*) INTO v_n
      FROM departures
     WHERE company_id = p_company
       AND bus_id = p_bus
       AND id <> IFNULL(p_departure, 0)
       AND status <> 'cancelled'
       AND deleted_at IS NULL
       AND scheduled_departure_at < DATE_ADD(p_end, INTERVAL v_gap MINUTE)
       AND DATE_ADD(scheduled_arrival_at, INTERVAL v_gap MINUTE) > p_start;
  END IF;
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'BUS_OVERLAP', MYSQL_ERRNO = 51011;
  END IF;

  -- maintenance bloquante (une fin NULL = indisponibilite sans date de fin)
  SELECT COUNT(*) INTO v_n
    FROM maintenance_records
   WHERE company_id = p_company
     AND bus_id = p_bus
     AND blocks_bus = 1
     AND status IN ('planned', 'in_progress')
     AND deleted_at IS NULL
     AND starts_at < p_end
     AND (ends_at IS NULL OR ends_at > p_start);
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'BUS_IN_MAINTENANCE', MYSQL_ERRNO = 51012;
  END IF;
END$$

-- Le chauffeur peut-il assurer le depart [p_start, p_end] ?
CREATE PROCEDURE sp_assert_driver_available(
  IN p_company   BIGINT UNSIGNED,
  IN p_departure BIGINT UNSIGNED,
  IN p_driver    BIGINT UNSIGNED,
  IN p_start     DATETIME,
  IN p_end       DATETIME,
  IN p_locking   TINYINT)           -- 1 = lecture verrouillante (service), 0 = triggers
BEGIN
  DECLARE v_rest   INT DEFAULT 0;
  DECLARE v_status VARCHAR(20) DEFAULT NULL;
  DECLARE v_n      INT DEFAULT 0;

  SELECT COALESCE(MAX(driver_min_rest_min), 0) INTO v_rest
    FROM companies WHERE id = p_company;

  -- verrou du chauffeur
  SELECT MAX(IF(deleted_at IS NULL, status, 'deleted')) INTO v_status
    FROM drivers WHERE company_id = p_company AND id = p_driver FOR UPDATE;

  IF v_status IS NOT NULL AND v_status <> 'active' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DRIVER_NOT_AVAILABLE', MYSQL_ERRNO = 51020;
  END IF;

  IF p_locking = 1 THEN
    SELECT COUNT(*) INTO v_n
      FROM departure_drivers dd
      JOIN departures d ON d.company_id = dd.company_id AND d.id = dd.departure_id
     WHERE dd.company_id = p_company
       AND dd.driver_id = p_driver
       AND dd.departure_id <> IFNULL(p_departure, 0)
       AND d.status <> 'cancelled'
       AND d.deleted_at IS NULL
       AND d.scheduled_departure_at < DATE_ADD(p_end, INTERVAL v_rest MINUTE)
       AND DATE_ADD(d.scheduled_arrival_at, INTERVAL v_rest MINUTE) > p_start
       FOR UPDATE;
  ELSE
    SELECT COUNT(*) INTO v_n
      FROM departure_drivers dd
      JOIN departures d ON d.company_id = dd.company_id AND d.id = dd.departure_id
     WHERE dd.company_id = p_company
       AND dd.driver_id = p_driver
       AND dd.departure_id <> IFNULL(p_departure, 0)
       AND d.status <> 'cancelled'
       AND d.deleted_at IS NULL
       AND d.scheduled_departure_at < DATE_ADD(p_end, INTERVAL v_rest MINUTE)
       AND DATE_ADD(d.scheduled_arrival_at, INTERVAL v_rest MINUTE) > p_start;
  END IF;
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DRIVER_OVERLAP', MYSQL_ERRNO = 51021;
  END IF;

  SELECT COUNT(*) INTO v_n
    FROM driver_absences
   WHERE company_id = p_company
     AND driver_id = p_driver
     AND deleted_at IS NULL
     AND starts_at < p_end
     AND ends_at > p_start;
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DRIVER_ABSENT', MYSQL_ERRNO = 51022;
  END IF;
END$$

-- Les chauffeurs DEJA affectes a un depart peuvent-ils tenir un nouvel horaire ?
-- (appelee quand les horaires d'un depart changent)
CREATE PROCEDURE sp_assert_departure_drivers_available(
  IN p_company   BIGINT UNSIGNED,
  IN p_departure BIGINT UNSIGNED,
  IN p_start     DATETIME,
  IN p_end       DATETIME)
BEGIN
  DECLARE v_rest INT DEFAULT 0;
  DECLARE v_n    INT DEFAULT 0;

  SELECT COALESCE(MAX(driver_min_rest_min), 0) INTO v_rest
    FROM companies WHERE id = p_company;

  -- verrou des chauffeurs du depart, dans l'ordre des identifiants (evite les deadlocks)
  SELECT COUNT(*) INTO v_n
    FROM (SELECT id FROM drivers
           WHERE company_id = p_company
             AND id IN (SELECT driver_id FROM departure_drivers
                         WHERE company_id = p_company AND departure_id = p_departure)
           ORDER BY id FOR UPDATE) locked_drivers;

  SELECT COUNT(*) INTO v_n
    FROM departure_drivers me
    JOIN departure_drivers other
      ON other.company_id = me.company_id
     AND other.driver_id = me.driver_id
     AND other.departure_id <> me.departure_id
    JOIN departures d
      ON d.company_id = other.company_id AND d.id = other.departure_id
   WHERE me.company_id = p_company
     AND me.departure_id = p_departure
     AND d.status <> 'cancelled'
     AND d.deleted_at IS NULL
     AND d.scheduled_departure_at < DATE_ADD(p_end, INTERVAL v_rest MINUTE)
     AND DATE_ADD(d.scheduled_arrival_at, INTERVAL v_rest MINUTE) > p_start;
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DRIVER_OVERLAP', MYSQL_ERRNO = 51021;
  END IF;

  SELECT COUNT(*) INTO v_n
    FROM departure_drivers me
    JOIN driver_absences a
      ON a.company_id = me.company_id AND a.driver_id = me.driver_id
   WHERE me.company_id = p_company
     AND me.departure_id = p_departure
     AND a.deleted_at IS NULL
     AND a.starts_at < p_end
     AND a.ends_at > p_start;
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DRIVER_ABSENT', MYSQL_ERRNO = 51022;
  END IF;
END$$

-- -----------------------------------------------------------------------------
--  3. Departs
-- -----------------------------------------------------------------------------

CREATE TRIGGER trg_departures_bi BEFORE INSERT ON departures FOR EACH ROW
BEGIN
  IF NEW.bus_id IS NOT NULL AND NEW.status <> 'cancelled' AND NEW.deleted_at IS NULL THEN
    CALL sp_assert_bus_available(NEW.company_id, NEW.id, NEW.bus_id,
                                 NEW.scheduled_departure_at, NEW.scheduled_arrival_at, 0);
  END IF;
END$$

CREATE TRIGGER trg_departures_bu BEFORE UPDATE ON departures FOR EACH ROW
BEGIN
  DECLARE v_primary   INT DEFAULT 0;
  DECLARE v_schedule_changed TINYINT DEFAULT 0;
  DECLARE v_reactivated      TINYINT DEFAULT 0;

  SET v_schedule_changed = (OLD.scheduled_departure_at <> NEW.scheduled_departure_at
                         OR OLD.scheduled_arrival_at   <> NEW.scheduled_arrival_at);
  SET v_reactivated = ((OLD.status = 'cancelled' AND NEW.status <> 'cancelled')
                    OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NULL));

  -- depart termine : le bus ne change plus
  IF OLD.status = 'completed' AND NOT (OLD.bus_id <=> NEW.bus_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DEPARTURE_COMPLETED_LOCKED', MYSQL_ERRNO = 51032;
  END IF;

  -- passage a un statut "affecte" : un chauffeur principal exactement
  IF NEW.status IN ('assigned', 'in_progress', 'completed')
     AND OLD.status IN ('planned', 'cancelled') THEN
    SELECT COUNT(*) INTO v_primary
      FROM departure_drivers
     WHERE company_id = NEW.company_id AND departure_id = NEW.id AND duty = 'primary';
    IF v_primary <> 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PRIMARY_DRIVER_REQUIRED', MYSQL_ERRNO = 51030;
    END IF;
  END IF;

  IF NEW.status <> 'cancelled' AND NEW.deleted_at IS NULL THEN
    IF NEW.bus_id IS NOT NULL
       AND (NOT (OLD.bus_id <=> NEW.bus_id) OR v_schedule_changed OR v_reactivated) THEN
      CALL sp_assert_bus_available(NEW.company_id, NEW.id, NEW.bus_id,
                                   NEW.scheduled_departure_at, NEW.scheduled_arrival_at, 0);
    END IF;
    IF v_schedule_changed OR v_reactivated THEN
      CALL sp_assert_departure_drivers_available(NEW.company_id, NEW.id,
                                   NEW.scheduled_departure_at, NEW.scheduled_arrival_at);
    END IF;
  END IF;
END$$

-- -----------------------------------------------------------------------------
--  4. Affectation des chauffeurs
-- -----------------------------------------------------------------------------

CREATE TRIGGER trg_departure_drivers_bi BEFORE INSERT ON departure_drivers FOR EACH ROW
BEGIN
  DECLARE v_start  DATETIME DEFAULT NULL;
  DECLARE v_end    DATETIME DEFAULT NULL;
  DECLARE v_status VARCHAR(20) DEFAULT NULL;

  SELECT MAX(scheduled_departure_at), MAX(scheduled_arrival_at),
         MAX(IF(deleted_at IS NULL, status, 'deleted'))
    INTO v_start, v_end, v_status
    FROM departures
   WHERE company_id = NEW.company_id AND id = NEW.departure_id;

  IF v_status = 'completed' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DEPARTURE_COMPLETED_LOCKED', MYSQL_ERRNO = 51032;
  END IF;
  IF v_status IS NOT NULL AND v_status NOT IN ('cancelled', 'deleted') THEN
    CALL sp_assert_driver_available(NEW.company_id, NEW.departure_id, NEW.driver_id, v_start, v_end, 0);
  END IF;
END$$

CREATE TRIGGER trg_departure_drivers_bu BEFORE UPDATE ON departure_drivers FOR EACH ROW
BEGIN
  DECLARE v_start  DATETIME DEFAULT NULL;
  DECLARE v_end    DATETIME DEFAULT NULL;
  DECLARE v_status VARCHAR(20) DEFAULT NULL;

  SELECT MAX(scheduled_departure_at), MAX(scheduled_arrival_at),
         MAX(IF(deleted_at IS NULL, status, 'deleted'))
    INTO v_start, v_end, v_status
    FROM departures
   WHERE company_id = NEW.company_id AND id = NEW.departure_id;

  IF v_status = 'completed' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DEPARTURE_COMPLETED_LOCKED', MYSQL_ERRNO = 51032;
  END IF;
  IF v_status IS NOT NULL AND v_status NOT IN ('cancelled', 'deleted')
     AND (OLD.driver_id <> NEW.driver_id OR OLD.departure_id <> NEW.departure_id) THEN
    CALL sp_assert_driver_available(NEW.company_id, NEW.departure_id, NEW.driver_id, v_start, v_end, 0);
  END IF;
  -- retrograder le chauffeur principal d'un depart deja affecte est interdit
  IF OLD.duty = 'primary' AND NEW.duty <> 'primary'
     AND v_status IN ('assigned', 'in_progress') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PRIMARY_DRIVER_LOCKED', MYSQL_ERRNO = 51031;
  END IF;
END$$

CREATE TRIGGER trg_departure_drivers_bd BEFORE DELETE ON departure_drivers FOR EACH ROW
BEGIN
  DECLARE v_status VARCHAR(20) DEFAULT NULL;

  SELECT MAX(IF(deleted_at IS NULL, status, 'deleted')) INTO v_status
    FROM departures
   WHERE company_id = OLD.company_id AND id = OLD.departure_id;

  IF v_status = 'completed' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DEPARTURE_COMPLETED_LOCKED', MYSQL_ERRNO = 51032;
  END IF;
  -- pour remplacer le principal : repasser le depart en "planned", modifier, re-affecter
  IF OLD.duty = 'primary' AND v_status IN ('assigned', 'in_progress') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PRIMARY_DRIVER_LOCKED', MYSQL_ERRNO = 51031;
  END IF;
END$$

DELIMITER ;

-- Fin de triggers.sql
