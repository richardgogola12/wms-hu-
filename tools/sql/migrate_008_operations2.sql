-- =====================================================================
-- MIGRÁCIA 008 – prevádzkové doplnky II
--   · slepá inventúra (skladník nevidí systémový stav)
--   · okamžitá platnosť zmeny práv bez odhlásenia
--   · obmedzenie prihlasovania podľa IP adresy
--     mysql -u root -p rga_wms < install/migrate_008_operations2.sql
-- =====================================================================
USE `rga_wms`;

ALTER TABLE `inventories`
  ADD COLUMN `is_blind` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`;

ALTER TABLE `roles`
  ADD COLUMN `perms_version` INT NOT NULL DEFAULT 1 AFTER `is_system`;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip_address` VARCHAR(45)  NOT NULL,
  `login`      VARCHAR(60)  NOT NULL DEFAULT '',
  `success`    TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_la_ip` (`ip_address`,`created_at`),
  KEY `idx_la_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
