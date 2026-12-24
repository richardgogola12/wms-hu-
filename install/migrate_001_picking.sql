-- =====================================================================
-- MIGRÁCIA 001 – evidencia vyskenovaného množstva (terminál)
-- Spustite iba pri aktualizácii existujúcej inštalácie:
--     mysql -u root -p wms_helios < install/migrate_001_picking.sql
-- Nová inštalácia zo schema.sql tieto stĺpce už obsahuje.
-- =====================================================================
USE `wms_helios`;

ALTER TABLE `document_items`
  ADD COLUMN `picked_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `note`,
  ADD COLUMN `picked_by` INT UNSIGNED NULL DEFAULT NULL AFTER `picked_quantity`,
  ADD COLUMN `picked_at` DATETIME NULL DEFAULT NULL AFTER `picked_by`;
