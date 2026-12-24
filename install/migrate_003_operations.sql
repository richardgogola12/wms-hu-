-- =====================================================================
-- MIGRÁCIA 003 – prevádzkové doplnky
--   · blokovanie účtu po neúspešných prihláseniach
--   · uzávierka účtovného obdobia
--   · zámok dokladu pri vybavovaní v termináli
--   · rezervácie zásob
--   · veľkosť balenia na karte tovaru
--   · expirácia šarže na skladovej karte (FEFO)
--
--     mysql -u root -p wms_helios < install/migrate_003_operations.sql
-- =====================================================================
USE `wms_helios`;

ALTER TABLE `users`
  ADD COLUMN `locked_until` DATETIME NULL DEFAULT NULL AFTER `failed_logins`;

ALTER TABLE `companies`
  ADD COLUMN `locked_until` DATE NULL DEFAULT NULL AFTER `currency`;

ALTER TABLE `documents`
  ADD COLUMN `locked_by` INT UNSIGNED NULL DEFAULT NULL AFTER `cancelled_at`,
  ADD COLUMN `locked_at` DATETIME NULL DEFAULT NULL AFTER `locked_by`,
  ADD COLUMN `is_reserved` TINYINT(1) NOT NULL DEFAULT 0 AFTER `locked_at`;

ALTER TABLE `products`
  ADD COLUMN `pack_size` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `max_stock`;

ALTER TABLE `stock_items`
  ADD COLUMN `expiry_date` DATE NULL DEFAULT NULL AFTER `avg_price`;
