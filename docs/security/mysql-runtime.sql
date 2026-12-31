-- DBA: provision a NEW local runtime account separately with a random password.
-- Adapt the existing user, host and schema first. Never apply to the migration owner.
-- No global grants, DDL, GRANT OPTION or changes to permission definitions / audit history.
GRANT SELECT ON transport_saas.roles TO 'tpv_web'@'localhost';
GRANT SELECT ON transport_saas.permissions TO 'tpv_web'@'localhost';
GRANT SELECT ON transport_saas.role_permissions TO 'tpv_web'@'localhost';
GRANT SELECT ON transport_saas.plans TO 'tpv_web'@'localhost';
GRANT SELECT ON transport_saas.payment_methods TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT ON transport_saas.user_roles TO 'tpv_web'@'localhost';
-- UPDATE privilege on one column permits SELECT ... FOR UPDATE for quota checks.
GRANT SELECT, INSERT, UPDATE (status) ON transport_saas.subscriptions TO 'tpv_web'@'localhost';
GRANT INSERT ON transport_saas.audit_logs TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.companies TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.users TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.drivers TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.buses TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.stops TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.routes TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.services TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.departures TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.incidents TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.fuel_logs TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.maintenance_records TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.insurance_policies TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.technical_inspections TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.documents TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.transaction_categories TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, UPDATE ON transport_saas.transactions TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, DELETE ON transport_saas.service_days TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, DELETE ON transport_saas.route_stops TO 'tpv_web'@'localhost';
GRANT SELECT, INSERT, DELETE ON transport_saas.departure_drivers TO 'tpv_web'@'localhost';
GRANT EXECUTE ON PROCEDURE transport_saas.sp_assert_bus_available TO 'tpv_web'@'localhost';
GRANT EXECUTE ON PROCEDURE transport_saas.sp_assert_driver_available TO 'tpv_web'@'localhost';
SHOW GRANTS FOR 'tpv_web'@'localhost';
