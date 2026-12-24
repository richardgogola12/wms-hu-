-- =====================================================================
-- MIGRÁCIA 010 – obnova zabudnutého hesla cez e-mail
--     mysql -u root -p wms_helios < install/migrate_010_password_reset.sql
-- =====================================================================
USE `wms_helios`;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64)     NOT NULL,
  `ip_address` VARCHAR(45)  NOT NULL DEFAULT '',
  `expires_at` DATETIME     NOT NULL,
  `used_at`    DATETIME         NULL DEFAULT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pr_token` (`token_hash`),
  KEY `idx_pr_user` (`user_id`,`expires_at`),
  CONSTRAINT `fk_pr_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
