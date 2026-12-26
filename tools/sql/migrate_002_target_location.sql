-- =====================================================================
-- MIGRÁCIA 002 – cieľová lokácia na riadku dokladu (prevodky)
-- Umožní presunúť jednu položku z rôznych lokácií na rôzne cieľové lokácie.
-- Spustite iba pri aktualizácii existujúcej inštalácie:
--     mysql -u root -p rga_wms < install/migrate_002_target_location.sql
-- =====================================================================
USE `rga_wms`;

ALTER TABLE `document_items`
  ADD COLUMN `target_location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `location_id`;
