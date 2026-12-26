-- =====================================================================
-- MIGRÁCIA 012 – nastavenia na serveri a kontext skladu
--
-- Dve veci, ktoré doteraz žili len v prehliadači a mali by žiť na serveri:
--
--   1. Nastavenie mriežok (stĺpce, triedenie, filtre, zoskupenie).
--      V prehliadači sa stratilo pri prechode na iný počítač a nedalo sa
--      zálohovať. Teraz je viazané na používateľa a je v zálohe databázy.
--
--   2. Zvolený sklad. Celý systém sa ním riadi, takže ho nestačí držať
--      v session – po odhlásení by sa zabudol a používateľ by si ho
--      musel vyberať každé ráno.
--
-- Migrácia je idempotentná: každú vec si najprv overí a dá sa spustiť
-- opakovane.
--   mysql -u root -p wms < install/migrate_012_context.sql
-- =====================================================================

DROP PROCEDURE IF EXISTS `wms12_add_column`;

DELIMITER $$
CREATE PROCEDURE `wms12_add_column`(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col)
  THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- ---------------------------------------------------------------------
-- 1. NASTAVENIA POUŽÍVATEĽA
--
--    Jeden riadok = jedna vec, ktorú si systém o používateľovi pamätá.
--    Kľúč je textový (napr. 'grid:products:0', 'warehouse'), hodnota je
--    JSON. Textový kľúč preto, lebo pribúdajú nové druhy nastavení
--    a pre každé zakladať stĺpec by znamenalo migráciu navyše.
--
--    Nastavenie je na dvojicu používateľ + spoločnosť: ten istý človek
--    má v inej firme iné sklady aj iné stĺpce.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_settings` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `company_id` INT UNSIGNED NOT NULL,
  `skey`       VARCHAR(120) NOT NULL,           -- napr. grid:products:0
  `svalue`     MEDIUMTEXT   NOT NULL,           -- JSON
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_us` (`user_id`, `company_id`, `skey`),
  KEY `idx_us_company` (`company_id`),
  CONSTRAINT `fk_us_user`    FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_us_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. POSLEDNÝ ZVOLENÝ SKLAD
--
--    Drží sa aj priamo pri väzbe používateľ–spoločnosť, aby sa dal
--    prečítať jedným dotazom pri prihlásení, bez siahania do nastavení.
-- ---------------------------------------------------------------------
CALL wms12_add_column('user_companies', 'last_warehouse_id',
  '`last_warehouse_id` INT UNSIGNED NULL DEFAULT NULL AFTER `restrict_warehouses`');

-- ---------------------------------------------------------------------
-- 3. PORADIE SKLADOV VO VÝBERE
--
--    Aby si firma vedela dať najpoužívanejší sklad navrch.
-- ---------------------------------------------------------------------
CALL wms12_add_column('warehouses', 'sort_order',
  '`sort_order` INT NOT NULL DEFAULT 0 AFTER `is_active`');

DROP PROCEDURE IF EXISTS `wms12_add_column`;

-- Kontrola: musí vrátiť tri riadky.
SELECT 'user_settings' AS co, COUNT(*) AS je FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_settings'
UNION ALL
SELECT 'user_companies.last_warehouse_id', COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_companies'
   AND COLUMN_NAME = 'last_warehouse_id'
UNION ALL
SELECT 'warehouses.sort_order', COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warehouses'
   AND COLUMN_NAME = 'sort_order';
