-- =====================================================================
-- MIGRÁCIA 007 – prístup používateľa na konkrétne sklady
-- Bez pridelenia vidí používateľ všetky sklady spoločnosti (ako doteraz).
--     mysql -u root -p wms_helios < install/migrate_007_warehouse_access.sql
-- =====================================================================
USE `wms_helios`;

ALTER TABLE `user_companies`
  ADD COLUMN `restrict_warehouses` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_default`;

CREATE TABLE IF NOT EXISTS `user_warehouses` (
  `user_id`      INT UNSIGNED NOT NULL,
  `company_id`   INT UNSIGNED NOT NULL,
  `warehouse_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`user_id`,`warehouse_id`),
  KEY `idx_uw_company` (`company_id`),
  KEY `idx_uw_wh` (`warehouse_id`),
  CONSTRAINT `fk_uw_user`    FOREIGN KEY (`user_id`)      REFERENCES `users`(`id`)      ON DELETE CASCADE,
  CONSTRAINT `fk_uw_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_uw_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
