-- =====================================================================
-- MIGRÁCIA 002 – cieľová lokácia na riadku dokladu (prevodky)
-- Umožní presunúť jednu položku z rôznych lokácií na rôzne cieľové lokácie.
-- Spustite iba pri aktualizácii existujúcej inštalácie:
--     mysql -u root -p wms_helios < install/migrate_002_target_location.sql
-- =====================================================================
USE `wms_helios`;

ALTER TABLE `document_items`
  ADD COLUMN `target_location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `location_id`;
