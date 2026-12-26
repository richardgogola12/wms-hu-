-- =====================================================================
-- MIGRÁCIA 015 – evidencia chýb aplikácie
--
-- Chyby doteraz končili v logu PHP na serveri. Vedel o nich len ten,
-- kto má prístup na server – teda nikto z tých, kto so systémom
-- pracuje. Chyba, ktorú obsluha vidí raz za týždeň a zavrie okno, sa
-- nikdy nedostala k nikomu, kto by ju vedel opraviť.
--
-- Rovnaká chyba na rovnakom mieste je jeden riadok s počítadlom, inak
-- by jedna chyba v cykle zaplnila tabuľku.
--
-- Spustenie (dá sa opakovane):
--   mysql -u root -p wms < install/migrate_015_errors.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS `app_errors` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `error_hash`   CHAR(32)     NOT NULL,
  `kind`         ENUM('EXCEPTION','DB','MAIL','WARNING') NOT NULL DEFAULT 'EXCEPTION',
  `message`      VARCHAR(500) NOT NULL,
  `last_message` VARCHAR(500) NOT NULL DEFAULT '',
  `file_path`    VARCHAR(255) NOT NULL DEFAULT '',
  `line_no`      INT          NOT NULL DEFAULT 0,
  `trace`        TEXT             NULL,
  `last_page`    VARCHAR(60)  NOT NULL DEFAULT '',
  `company_id`   INT UNSIGNED     NULL DEFAULT NULL,
  `last_user_id` INT UNSIGNED     NULL DEFAULT NULL,
  `hit_count`    INT UNSIGNED NOT NULL DEFAULT 1,
  `first_seen`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_resolved`  TINYINT(1)   NOT NULL DEFAULT 0,
  `resolved_by`  INT UNSIGNED     NULL DEFAULT NULL,
  `resolved_at`  DATETIME         NULL DEFAULT NULL,
  `resolve_note` VARCHAR(200) NOT NULL DEFAULT '',
  `notified_at`  DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_err_hash` (`error_hash`),
  KEY `idx_err_open` (`is_resolved`,`last_seen`),
  KEY `idx_err_kind` (`kind`,`last_seen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Právo na prezeranie chýb. Dostane ho administrátor; vedúci skladu
-- ho má cez celý modul Správa len vtedy, keď mu ho niekto pridelí.
INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'admin.errors','Chyby aplikácie','Správa' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'admin.errors');

INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` = 'ADMIN' AND p.`code` = 'admin.errors'
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Kontrola: musí vrátiť dva riadky s hodnotou 1.
SELECT 'tabulka app_errors' AS co, COUNT(*) AS je FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_errors'
UNION ALL
SELECT 'pravo admin.errors', COUNT(*) FROM `permissions` WHERE `code` = 'admin.errors';
