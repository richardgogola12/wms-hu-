-- =====================================================================
-- MIGRÁCIA 004 – odolnosť terminálu voči výpadku signálu
-- Tokeny skenov: server rozpozná zopakovaný sken a nezapočíta ho dvakrát.
--     mysql -u root -p rga_wms < install/migrate_004_offline.sql
-- =====================================================================
USE `rga_wms`;

CREATE TABLE IF NOT EXISTS `scan_tokens` (
  `token`      CHAR(16)     NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token`),
  KEY `idx_st_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_slovak_ci;
