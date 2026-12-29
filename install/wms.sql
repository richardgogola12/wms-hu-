-- =====================================================================
--  WMS – jediný inštalačný súbor
--
--  Najjednoduchšie: webový inštalátor  https://vas-server/wms/install.php
--  (databázu len vytvorte prázdnu, inštalátor tento súbor spustí sám).
--
--  Ručne:  mysql -u POUZIVATEL -p NAZOV_DATABAZY < install/wms.sql
--          alebo phpMyAdmin → vybrať databázu → Import → tento súbor
--
--  Na prázdnej databáze vytvorí všetky tabuľky a základné údaje. Na existujúcej
--  databáze dorovná, čo chýba – stĺpce, indexy, cudzie kľúče aj zmenené
--  typy. Dá sa spustiť opakovane; druhé spustenie neurobí nič.
--
--  TENTO SÚBOR SA NEUPRAVUJE RUČNE. Generuje ho `tools/build_sql.py`
--  z `tools/sql/schema.sql`, ktorý je jediným zdrojom pravdy. Keby sa
--  upravoval tu, obe podoby databázy by sa opäť rozišli – presne to
--  sa stalo starým migráciám.
-- =====================================================================

-- =====================================================================
-- WMS  |  MySQL 8.0 / MariaDB 10.5+  |  schema.sql
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Databázu si vytvorte a vyberte vopred (názov je na vás, nastaví sa
-- v config.php); súbor sa spúšťa v nej:  mysql -u … -p NAZOV < wms.sql

-- ---------------------------------------------------------------------
-- 1. SPOLOČNOSTI (multi-company)
-- ---------------------------------------------------------------------


-- ---------------------------------------------------------------------
-- POMOCNÉ PROCEDÚRY
--
-- MySQL nevie `ADD COLUMN IF NOT EXISTS`. Keď jeden stĺpec v ALTER-e už
-- existuje, zlyhá celý príkaz a zvyšok sa nepridá – a to potichu. Preto
-- sa každá zmena pýta `information_schema`, či ju vôbec treba.
-- ---------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `wms_add_column`;
DROP PROCEDURE IF EXISTS `wms_add_index`;
DROP PROCEDURE IF EXISTS `wms_add_fk`;
DROP PROCEDURE IF EXISTS `wms_set_column`;

-- Sem sa zapíše, čo sa nepodarilo. Na konci sa to vypíše a tabuľka
-- zmizne – nezostáva po nej v databáze nič.
--
-- Zámerne NIE dočasná: phpMyAdmin vie veľký súbor spracovať po častiach
-- a dočasná tabuľka by medzitým zanikla aj s procedúrami, ktoré do nej
-- zapisujú.
CREATE TABLE IF NOT EXISTS `wms_install_log` (
  `co`     VARCHAR(40)  NOT NULL,
  `detail` VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
TRUNCATE TABLE `wms_install_log`;

DELIMITER $$

CREATE PROCEDURE `wms_add_column`(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl
                    AND COLUMN_NAME = col) THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms_add_index`(IN tbl VARCHAR(64), IN idx VARCHAR(64), IN ddl TEXT)
BEGIN
  -- Index je o rýchlosť, nie o správnosť – keď sa nepodarí (napr. keď
  -- hosting obmedzuje dĺžku kľúča), zapíše sa to a pokračuje sa.
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION
  BEGIN
    INSERT INTO `wms_install_log` (`co`, `detail`)
    VALUES ('index', CONCAT(tbl, '.', idx));
  END;

  IF EXISTS (SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl)
     AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl
                        AND INDEX_NAME = idx) THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms_add_fk`(IN tbl VARCHAR(64), IN fk VARCHAR(64), IN ddl TEXT)
BEGIN
  -- Meno cudzieho kľúča je v InnoDB jedinečné v rámci CELEJ databázy,
  -- nie iba tabuľky. Keď sa hľadalo len v tabuľke, kľúč založený
  -- staršou verziou sa nenašiel, pridal sa druhýkrát a MySQL to odmietlo
  -- hláškou 1823 „Failed to add the foreign key constraint to system
  -- tables". Preto sa pozerá do REFERENTIAL_CONSTRAINTS podľa mena.
  --
  -- Keby to aj tak zlyhalo (na zdieľanom hostingu sa stáva, že kľúč
  -- zostane v dátovom slovníku po neúspešnom pokuse), zapíše sa to a
  -- pokračuje sa ďalej. Prerušiť kvôli jednému kľúču celú inštaláciu by
  -- bolo horšie než ho nemať – zoznam neúspešných sa vypíše na konci.
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION
  BEGIN
    INSERT INTO `wms_install_log` (`co`, `detail`)
    VALUES ('cudzí kľúč', CONCAT(tbl, '.', fk));
  END;

  IF EXISTS (SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl)
     AND NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
                      WHERE CONSTRAINT_SCHEMA = DATABASE()
                        AND CONSTRAINT_NAME = fk)
     AND NOT EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                      WHERE TABLE_SCHEMA = DATABASE()
                        AND CONSTRAINT_NAME = fk
                        AND CONSTRAINT_TYPE = 'FOREIGN KEY') THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD CONSTRAINT `', fk, '` ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

-- Zrovná typ stĺpca, keď sa líši. Používa sa hlavne na ENUM-y, do
-- ktorých časom pribudli hodnoty: `document_items.doc_type`, stavy
-- dokladov a podobne. Keď typ sedí, neurobí nič – prestavba tabuľky
-- na veľkej databáze trvá a nemá sa robiť zbytočne.
CREATE PROCEDURE `wms_set_column`(IN tbl VARCHAR(64), IN col VARCHAR(64),
                                  IN want TEXT, IN ddl TEXT)
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl
                AND COLUMN_NAME = col
                AND LOWER(REPLACE(COLUMN_TYPE,' ','')) <> LOWER(REPLACE(want,' ',''))) THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` MODIFY COLUMN `', col, '` ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

DELIMITER ;


-- =====================================================================
--  1. TABUĽKY
--     Na prázdnej databáze sa vytvoria tu a celý oddiel 2 je potom
--     zbytočný. Na existujúcej sa preskočia a dorovná ich oddiel 2.
-- =====================================================================

CREATE TABLE IF NOT EXISTS `companies` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`        VARCHAR(20)  NOT NULL,
  `name`        VARCHAR(150) NOT NULL,
  `ico`         VARCHAR(20)      NULL,
  `dic`         VARCHAR(20)      NULL,
  `ic_dph`      VARCHAR(20)      NULL,
  `street`      VARCHAR(150)     NULL,
  `city`        VARCHAR(100)     NULL,
  `zip`         VARCHAR(10)      NULL,
  `country`     VARCHAR(60)  NOT NULL DEFAULT 'Slovensko',
  `phone`       VARCHAR(40)      NULL,
  `email`       VARCHAR(120)     NULL,
  `currency`    VARCHAR(3)   NOT NULL DEFAULT 'EUR',
  `valuation_method` ENUM('AVG','FIFO') NOT NULL DEFAULT 'AVG',
  `home_currency_id` INT UNSIGNED NULL DEFAULT NULL,
  `gs1_prefix`   VARCHAR(10) NOT NULL DEFAULT '',   -- prefix GS1 pre EAN-13 a SSCC
  `ean_counter`  INT UNSIGNED NOT NULL DEFAULT 0,
  `sscc_counter` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATE            NULL DEFAULT NULL,   -- uzávierka: do tohto dátumu sa nedá účtovať
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_companies_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`       VARCHAR(60)  NOT NULL,
  `email`          VARCHAR(120) NOT NULL,
  `password_hash`  VARCHAR(255) NOT NULL,
  `scan_pin_hash`  VARCHAR(255)     NULL DEFAULT NULL,   -- PIN do skenera (NULL = predvolený 1111)
  `scan_pin_fails` TINYINT UNSIGNED NOT NULL DEFAULT 0, -- chybné PINy za sebou (5 = zablokovaný)
  `full_name`      VARCHAR(120) NOT NULL,
  `phone`          VARCHAR(40)      NULL,
  `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
  `is_superadmin`  TINYINT(1)   NOT NULL DEFAULT 0,
  `last_login_at`  DATETIME         NULL DEFAULT NULL,
  `failed_logins`  INT          NOT NULL DEFAULT 0,
  `locked_until`   DATETIME         NULL DEFAULT NULL,   -- dočasné zablokovanie po neúspešných pokusoch
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `roles` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED     NULL DEFAULT NULL,   -- NULL = systémová rola
  `code`        VARCHAR(30)  NOT NULL,
  `name`        VARCHAR(80)  NOT NULL,
  `description` VARCHAR(255)     NULL,
  `is_system`   TINYINT(1)   NOT NULL DEFAULT 0,
  `perms_version` INT        NOT NULL DEFAULT 1,   -- zvýši sa pri zmene práv roly
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_code` (`company_id`,`code`),
  CONSTRAINT `fk_roles_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `permissions` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`        VARCHAR(60)  NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `module`      VARCHAR(40)  NOT NULL,
  `description` VARCHAR(255)     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id`       INT UNSIGNED NOT NULL,
  `permission_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `idx_rp_perm` (`permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_companies` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     INT UNSIGNED NOT NULL,
  `company_id`  INT UNSIGNED NOT NULL,
  `role_id`     INT UNSIGNED NOT NULL,
  `is_default`  TINYINT(1)   NOT NULL DEFAULT 0,
  `restrict_warehouses` TINYINT(1) NOT NULL DEFAULT 0,
  `last_warehouse_id` INT UNSIGNED NULL DEFAULT NULL,  -- naposledy zvolený sklad
  `scan_rights` VARCHAR(40) NULL DEFAULT NULL,       -- čo smie v skeneri: PR,VY,PP,KO,INV (NULL = podľa roly, '' = nič)
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_uc` (`user_id`,`company_id`),
  KEY `idx_uc_company` (`company_id`),
  KEY `idx_uc_role` (`role_id`),
  CONSTRAINT `fk_uc_user`    FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_uc_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_uc_role`    FOREIGN KEY (`role_id`)    REFERENCES `roles`(`id`)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `warehouses` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `street`      VARCHAR(150)     NULL,
  `city`        VARCHAR(100)     NULL,
  `zip`         VARCHAR(10)      NULL,
  `is_default`  TINYINT(1)   NOT NULL DEFAULT 0,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order`   INT NOT NULL DEFAULT 0,            -- poradie vo výbere skladu
  `max_scanners` INT UNSIGNED NULL DEFAULT NULL,    -- koľko skenerov smie sklad mať (NULL = bez obmedzenia)
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wh_code` (`company_id`,`code`),
  CONSTRAINT `fk_wh_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `locations` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `warehouse_id` INT UNSIGNED NOT NULL,
  `code`         VARCHAR(30)  NOT NULL,
  `name`         VARCHAR(120)     NULL,
  `zone`         VARCHAR(30)      NULL,
  `rack`         VARCHAR(30)      NULL,
  `shelf_level`  VARCHAR(30)      NULL,
  `pos_code`     VARCHAR(30)      NULL,
  `capacity`     DECIMAL(15,3) NOT NULL DEFAULT 0,
  `max_weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0,
  `max_volume_m3` DECIMAL(12,4) NOT NULL DEFAULT 0,
  `capacity_mode` ENUM('OFF','WARN','BLOCK') NOT NULL DEFAULT 'OFF',
  `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_loc_code` (`warehouse_id`,`code`),
  KEY `idx_loc_zone` (`warehouse_id`,`zone`),
  CONSTRAINT `fk_loc_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `partners` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `code`           VARCHAR(20)  NOT NULL,
  `name`           VARCHAR(150) NOT NULL,
  `partner_type`   ENUM('SUPPLIER','CUSTOMER','BOTH') NOT NULL DEFAULT 'BOTH',
  `price_level_id` INT UNSIGNED     NULL DEFAULT NULL,  -- cenová úroveň partnera
  `discount_pct`   DECIMAL(6,3) NOT NULL DEFAULT 0,     -- individuálna zľava v %
  `currency_id`    INT UNSIGNED     NULL DEFAULT NULL,  -- mena, v ktorej s ním obchodujeme
  `ico`            VARCHAR(20)      NULL,
  `dic`            VARCHAR(20)      NULL,
  `ic_dph`         VARCHAR(20)      NULL,
  `street`         VARCHAR(150)     NULL,
  `city`           VARCHAR(100)     NULL,
  `zip`            VARCHAR(10)      NULL,
  `country`        VARCHAR(60)  NOT NULL DEFAULT 'Slovensko',
  `email`          VARCHAR(120)     NULL,
  `phone`          VARCHAR(40)      NULL,
  `contact_person` VARCHAR(120)     NULL,
  `note`           TEXT             NULL,
  `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_partner_code` (`company_id`,`code`),
  KEY `idx_partner_name` (`company_id`,`name`),
  KEY `idx_partner_plev` (`price_level_id`),
  CONSTRAINT `fk_partner_plev` FOREIGN KEY (`price_level_id`) REFERENCES `price_levels`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_partner_cur` FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_partner_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `units` (
  `id`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`      VARCHAR(10) NOT NULL,
  `name`      VARCHAR(60) NOT NULL,
  `decimals`  TINYINT     NOT NULL DEFAULT 3,
  `is_active` TINYINT(1)  NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_units_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_categories` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `parent_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `code`       VARCHAR(20)  NOT NULL,
  `name`       VARCHAR(120) NOT NULL,
  `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cat_code` (`company_id`,`code`),
  KEY `idx_cat_parent` (`parent_id`),
  CONSTRAINT `fk_cat_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cat_parent`  FOREIGN KEY (`parent_id`)  REFERENCES `product_categories`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`          INT UNSIGNED NOT NULL,
  `code`                VARCHAR(40)  NOT NULL,
  `ean`                 VARCHAR(20)      NULL,
  `name`                VARCHAR(200) NOT NULL,
  `description`         TEXT             NULL,
  `category_id`         INT UNSIGNED     NULL DEFAULT NULL,
  `unit_id`             INT UNSIGNED NOT NULL,
  `vat_rate`            DECIMAL(5,2)  NOT NULL DEFAULT 23.00,
  `purchase_price`      DECIMAL(15,4) NOT NULL DEFAULT 0,
  `sale_price`          DECIMAL(15,4) NOT NULL DEFAULT 0,
  `min_stock`           DECIMAL(15,3) NOT NULL DEFAULT 0,
  `max_stock`           DECIMAL(15,3) NOT NULL DEFAULT 0,
  `default_supplier_id` INT UNSIGNED     NULL DEFAULT NULL,  -- hlavný dodávateľ
  `pack_size`           DECIMAL(15,3) NOT NULL DEFAULT 0,   -- počet MJ v balení (0 = nepoužíva sa)
  `weight_kg`           DECIMAL(12,3) NOT NULL DEFAULT 0,
  `volume_m3`           DECIMAL(12,4) NOT NULL DEFAULT 0,
  `batch_tracked`       TINYINT(1)   NOT NULL DEFAULT 0,
  `serial_tracked`      TINYINT(1)   NOT NULL DEFAULT 0,
  -- výdaj do mínusu: tovar sa smie vydať aj bez zásoby (s právom stock.negative)
  `allow_negative`      TINYINT(1)   NOT NULL DEFAULT 0,
  `default_location_id` INT UNSIGNED     NULL DEFAULT NULL,  -- kam tovar patrí (riadené zakladanie)
  `is_active`           TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prod_code` (`company_id`,`code`),
  KEY `idx_prod_name` (`company_id`,`name`),
  KEY `idx_prod_ean`  (`company_id`,`ean`),
  KEY `idx_prod_cat`  (`category_id`),
  KEY `idx_prod_unit` (`unit_id`),
  KEY `idx_prod_active` (`company_id`,`is_active`),
  KEY `idx_prod_supplier` (`default_supplier_id`),
  KEY `idx_prod_defloc` (`default_location_id`),
  CONSTRAINT `fk_prod_supplier` FOREIGN KEY (`default_supplier_id`) REFERENCES `partners`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_prod_company` FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_prod_cat`     FOREIGN KEY (`category_id`) REFERENCES `product_categories`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_prod_unit`    FOREIGN KEY (`unit_id`)     REFERENCES `units`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `document_series` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`    INT UNSIGNED NOT NULL,
  `doc_type`      ENUM('PR','VY','PP','VO','VD','IP','IM') NOT NULL,
  `code`          VARCHAR(20)  NOT NULL,
  `name`          VARCHAR(100) NOT NULL,
  `prefix`        VARCHAR(10)  NOT NULL DEFAULT '',
  `year_part`     SMALLINT     NOT NULL,
  `number_length` TINYINT      NOT NULL DEFAULT 5,
  `next_number`   INT UNSIGNED NOT NULL DEFAULT 1,
  `is_default`    TINYINT(1)   NOT NULL DEFAULT 0,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_series_code` (`company_id`,`code`,`year_part`),
  KEY `idx_series_type` (`company_id`,`doc_type`),
  CONSTRAINT `fk_series_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `documents` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`         INT UNSIGNED NOT NULL,
  `doc_type`           ENUM('PR','VY','PP','VO','VD','IP','IM') NOT NULL,
  `series_id`          INT UNSIGNED NOT NULL,
  `number`             VARCHAR(30)  NOT NULL,
  `doc_date`           DATE         NOT NULL,
  `warehouse_id`       INT UNSIGNED NOT NULL,
  `target_warehouse_id` INT UNSIGNED    NULL DEFAULT NULL,
  `partner_id`         INT UNSIGNED     NULL DEFAULT NULL,
  `currency_id`        INT UNSIGNED     NULL DEFAULT NULL,
  `exchange_rate`      DECIMAL(18,6) NOT NULL DEFAULT 1,
  `status`             ENUM('DRAFT','CONFIRMED','POSTED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  `external_number`    VARCHAR(50)      NULL,
  `reference`          VARCHAR(100)     NULL,
  `note`               TEXT             NULL,
  `total_quantity`     DECIMAL(15,3) NOT NULL DEFAULT 0,
  `total_value`        DECIMAL(15,2) NOT NULL DEFAULT 0,
  `item_count`         INT          NOT NULL DEFAULT 0,
  `source_document_id` INT UNSIGNED     NULL DEFAULT NULL,
  `created_by`         INT UNSIGNED NOT NULL,
  `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`         INT UNSIGNED     NULL DEFAULT NULL,
  `updated_at`         DATETIME         NULL DEFAULT NULL,
  `posted_by`          INT UNSIGNED     NULL DEFAULT NULL,
  `posted_at`          DATETIME         NULL DEFAULT NULL,
  `cancelled_by`       INT UNSIGNED     NULL DEFAULT NULL,
  `cancelled_at`       DATETIME         NULL DEFAULT NULL,
  `order_id`           INT UNSIGNED     NULL DEFAULT NULL,   -- príjemka vytvorená z objednávky
  `sales_order_id`     INT UNSIGNED     NULL DEFAULT NULL,   -- výdajka z odberateľskej objednávky
  `wave_id`            INT UNSIGNED     NULL DEFAULT NULL,   -- vlna vychystávania
  `claim_id`           INT UNSIGNED     NULL DEFAULT NULL,   -- reklamácia, ku ktorej doklad patrí
  `locked_by`          INT UNSIGNED     NULL DEFAULT NULL,   -- terminál: kto doklad vybavuje
  `locked_at`          DATETIME         NULL DEFAULT NULL,
  `is_reserved`        TINYINT(1)   NOT NULL DEFAULT 0,      -- zásoba je rezervovaná
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_doc_number` (`company_id`,`number`),
  KEY `idx_doc_list`   (`company_id`,`doc_type`,`status`,`doc_date`),
  KEY `idx_doc_wh`     (`warehouse_id`),
  KEY `idx_doc_target` (`target_warehouse_id`),
  KEY `idx_doc_partner`(`partner_id`),
  KEY `idx_doc_series` (`series_id`),
  KEY `idx_doc_source` (`source_document_id`),
  KEY `idx_doc_cb`     (`created_by`),
  KEY `idx_doc_so` (`sales_order_id`),
  KEY `idx_doc_order` (`order_id`),
  KEY `idx_doc_wave` (`wave_id`),
  CONSTRAINT `fk_doc_so` FOREIGN KEY (`sales_order_id`) REFERENCES `orders`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_doc_order` FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_doc_cur` FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_doc_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_doc_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_doc_twh`     FOREIGN KEY (`target_warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_doc_partner` FOREIGN KEY (`partner_id`)   REFERENCES `partners`(`id`)   ON DELETE SET NULL,
  CONSTRAINT `fk_doc_series`  FOREIGN KEY (`series_id`)    REFERENCES `document_series`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_doc_user`    FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `document_items` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id` INT UNSIGNED NOT NULL,
  `line_no`     INT          NOT NULL DEFAULT 1,
  `product_id`  INT UNSIGNED NOT NULL,
  `location_id` INT UNSIGNED NOT NULL DEFAULT 0,   -- 0 = bez lokácie
  `target_location_id` INT UNSIGNED NOT NULL DEFAULT 0,  -- cieľová lokácia pri prevodke
  `batch_no`    VARCHAR(50)  NOT NULL DEFAULT '',
  `expiry_date` DATE             NULL DEFAULT NULL,
  `serial_no`   VARCHAR(60)  NOT NULL DEFAULT '',
  `quantity`    DECIMAL(15,3) NOT NULL DEFAULT 0,
  `unit_id`     INT UNSIGNED NOT NULL,
  `unit_factor` DECIMAL(18,6) NOT NULL DEFAULT 1,   -- koľko evidenčných MJ je v jednotke dokladu
  `unit_price`  DECIMAL(15,4) NOT NULL DEFAULT 0,
  `discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0,
  `landed_cost`  DECIMAL(15,4) NOT NULL DEFAULT 0,  -- rozpustené súvisiace náklady
  `vat_rate`    DECIMAL(5,2)  NOT NULL DEFAULT 23.00,
  `line_total`  DECIMAL(15,2) NOT NULL DEFAULT 0,
  `note`        VARCHAR(255) NOT NULL DEFAULT '',
  `picked_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,  -- skutočne naskenované v termináli
  -- Koľko tento riadok naozaj odložil zo zásoby. Zapisuje sa pri potvrdení
  -- dokladu a pri uvoľnení sa vracia presne toľko. Bez toho sa rezervácia
  -- dopočítavala z množstva a lokácie riadku – a keď terminál riadok
  -- rozdelil alebo zmazal, vrátilo sa inam, než sa odložilo.
  `reserved_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `picked_by`   INT UNSIGNED     NULL DEFAULT NULL,
  `picked_at`   DATETIME         NULL DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_di_doc`  (`document_id`,`line_no`),
  KEY `idx_di_prod` (`product_id`),
  KEY `idx_di_unit` (`unit_id`),
  CONSTRAINT `fk_di_doc`  FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_di_prod` FOREIGN KEY (`product_id`)  REFERENCES `products`(`id`)  ON DELETE RESTRICT,
  CONSTRAINT `fk_di_unit` FOREIGN KEY (`unit_id`)     REFERENCES `units`(`id`)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_items` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`       INT UNSIGNED NOT NULL,
  `warehouse_id`     INT UNSIGNED NOT NULL,
  `product_id`       INT UNSIGNED NOT NULL,
  `location_id`      INT UNSIGNED NOT NULL DEFAULT 0,
  `batch_no`         VARCHAR(50)  NOT NULL DEFAULT '',
  `quantity`         DECIMAL(15,3) NOT NULL DEFAULT 0,
  `reserved_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `blocked_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,  -- karanténa, poškodené, pozastavené
  `avg_price`        DECIMAL(15,4) NOT NULL DEFAULT 0,
  `expiry_date`      DATE             NULL DEFAULT NULL,   -- expirácia šarže (FEFO)
  `last_movement_at` DATETIME         NULL DEFAULT NULL,
  `updated_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stock` (`company_id`,`warehouse_id`,`product_id`,`location_id`,`batch_no`),
  KEY `idx_stock_prod` (`product_id`),
  KEY `idx_stock_wh`   (`warehouse_id`),
  CONSTRAINT `fk_st_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  -- RESTRICT, nie CASCADE: zmazanie skladu alebo karty by inak ticho
  -- odnieslo aj zásobu na nej. Dokiaľ existujú pohyby, chránil to ich
  -- vlastný RESTRICT – ale po archivácii pohybov tá ochrana zmizla.
  -- Číselníky sa aj tak nemažú, len deaktivujú (pages/products.php).
  CONSTRAINT `fk_st_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_st_prod`    FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`       INT UNSIGNED NOT NULL,
  `warehouse_id`     INT UNSIGNED NOT NULL,
  `product_id`       INT UNSIGNED NOT NULL,
  `location_id`      INT UNSIGNED NOT NULL DEFAULT 0,
  `batch_no`         VARCHAR(50)  NOT NULL DEFAULT '',
  `document_id`      INT UNSIGNED     NULL DEFAULT NULL,
  `document_item_id` INT UNSIGNED     NULL DEFAULT NULL,
  `doc_type`         ENUM('PR','VY','PP','VO','VD','IP','IM','PL') NOT NULL,  -- PL = presun medzi lokáciami
  `movement_type`    ENUM('IN','OUT') NOT NULL,
  `quantity`         DECIMAL(15,3) NOT NULL,
  `quantity_before`  DECIMAL(15,3) NOT NULL DEFAULT 0,
  `quantity_after`   DECIMAL(15,3) NOT NULL DEFAULT 0,
  `unit_price`       DECIMAL(15,4) NOT NULL DEFAULT 0,
  `total_value`      DECIMAL(15,2) NOT NULL DEFAULT 0,
  `movement_date`    DATE         NOT NULL,
  `note`             VARCHAR(255) NOT NULL DEFAULT '',
  `created_by`       INT UNSIGNED NOT NULL,
  `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mv_company` (`company_id`,`movement_date`),
  KEY `idx_mv_prod`    (`product_id`,`movement_date`),
  KEY `idx_mv_doc`     (`document_id`),
  KEY `idx_mv_wh`      (`warehouse_id`),
  KEY `idx_mv_user`    (`created_by`),
  CONSTRAINT `fk_mv_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_mv_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mv_prod`    FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE RESTRICT,
  CONSTRAINT `fk_mv_doc`     FOREIGN KEY (`document_id`)  REFERENCES `documents`(`id`)  ON DELETE SET NULL,
  CONSTRAINT `fk_mv_user`    FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED NOT NULL,
  `key_hash`     CHAR(64)     NOT NULL,
  `kind`         VARCHAR(10)  NOT NULL DEFAULT 'PC',      -- PC / TERMINAL
  `ip_address`   VARCHAR(45)  NOT NULL DEFAULT '',
  `user_agent`   VARCHAR(255) NOT NULL DEFAULT '',
  `device_uid`   CHAR(32)     NOT NULL DEFAULT '',        -- skener (scanner_devices.device_uid)
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `seat_until`   DATETIME         NULL DEFAULT NULL,      -- dokedy drží miesto v licencii
  `revoked_at`   DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_usess_key` (`key_hash`),
  KEY `idx_usess_user` (`user_id`,`revoked_at`,`last_seen_at`),
  KEY `idx_usess_seen` (`last_seen_at`),
  KEY `idx_usess_seat` (`kind`,`seat_until`),
  CONSTRAINT `fk_usess_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `scanner_devices` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `warehouse_id` INT UNSIGNED NOT NULL,
  `device_uid`   CHAR(32)     NOT NULL,
  `name`         VARCHAR(60)  NOT NULL DEFAULT '',
  `kind`         VARCHAR(10)  NOT NULL DEFAULT 'WEB',     -- APP / WEB
  `model`        VARCHAR(120) NOT NULL DEFAULT '',
  `app_version`  VARCHAR(20)  NOT NULL DEFAULT '',
  `last_user_id` INT UNSIGNED     NULL DEFAULT NULL,
  `last_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_blocked`   TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_scd_dev_wh` (`device_uid`,`warehouse_id`),
  KEY `idx_scd_wh` (`warehouse_id`),
  KEY `idx_scd_company` (`company_id`),
  CONSTRAINT `fk_scd_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_scd_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_scd_user`    FOREIGN KEY (`last_user_id`) REFERENCES `users`(`id`)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `product_barcodes` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `code`       VARCHAR(60)  NOT NULL,
  `pack_qty`   DECIMAL(15,3) NOT NULL DEFAULT 1,
  `note`       VARCHAR(100) NOT NULL DEFAULT '',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pb_code` (`company_id`,`code`),
  KEY `idx_pb_product` (`product_id`),
  CONSTRAINT `fk_pb_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pb_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `supplier_prices` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `partner_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0,
  `min_qty`    DECIMAL(15,3) NOT NULL DEFAULT 0,
  `valid_from` DATE         NOT NULL,
  `valid_to`   DATE             NULL DEFAULT NULL,
  `supplier_code` VARCHAR(60) NOT NULL DEFAULT '',
  `note`       VARCHAR(150) NOT NULL DEFAULT '',
  `created_by` INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sp_lookup` (`company_id`,`product_id`,`partner_id`,`valid_from`),
  KEY `idx_sp_partner` (`partner_id`),
  CONSTRAINT `fk_sp_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_partner` FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_sp_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_sp_user`    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `orders` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `order_type`     ENUM('PURCHASE','SALES') NOT NULL DEFAULT 'PURCHASE',
  `warehouse_id`   INT UNSIGNED NOT NULL,
  `partner_id`     INT UNSIGNED     NULL DEFAULT NULL,
  `currency_id`    INT UNSIGNED     NULL DEFAULT NULL,
  `exchange_rate`  DECIMAL(18,6) NOT NULL DEFAULT 1,
  `number`         VARCHAR(30)  NOT NULL,
  `status`         ENUM('DRAFT','SENT','CONFIRMED','PARTIAL','COMPLETED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  --   DRAFT      rozpracovaná, nič nie je odložené
  --   SENT       dodávateľská: odoslaná dodávateľovi
  --   CONFIRMED  odberateľská: potvrdená, tovar je odložený (rezervovaný)
  --   PARTIAL    časť už prišla / odišla
  --   COMPLETED  vybavená
  --   CANCELLED  zrušená, rezervácie vrátené
  `order_date`     DATE         NOT NULL,
  `expected_date`  DATE             NULL DEFAULT NULL,
  `required_date`  DATE             NULL DEFAULT NULL,  -- odberateľ chce mať tovar do
  `confirmed_at`   DATETIME         NULL DEFAULT NULL,  -- kedy sa potvrdila a odložil tovar
  `reference`      VARCHAR(100) NOT NULL DEFAULT '',
  `delivery_address` VARCHAR(200) NOT NULL DEFAULT '',
  `note`           TEXT             NULL,
  `item_count`     INT          NOT NULL DEFAULT 0,
  `total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `total_value`    DECIMAL(15,2) NOT NULL DEFAULT 0,
  `created_by`     INT UNSIGNED NOT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sent_at`        DATETIME         NULL DEFAULT NULL,
  `closed_at`      DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ord_number` (`company_id`,`number`),
  KEY `idx_ord_status` (`company_id`,`status`),
  KEY `idx_ord_partner` (`partner_id`),
  KEY `idx_ord_wh` (`warehouse_id`),
  KEY `idx_ord_type` (`company_id`,`order_type`,`status`),
  CONSTRAINT `fk_ord_currency` FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ord_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_ord_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ord_partner` FOREIGN KEY (`partner_id`)   REFERENCES `partners`(`id`)   ON DELETE SET NULL,
  CONSTRAINT `fk_ord_user`    FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_items` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`          INT UNSIGNED NOT NULL,
  `line_no`           INT          NOT NULL DEFAULT 1,
  `product_id`        INT UNSIGNED NOT NULL,
  `quantity`          DECIMAL(15,3) NOT NULL DEFAULT 0,
  `received_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `reserved_quantity`  DECIMAL(15,3) NOT NULL DEFAULT 0,  -- odložené pre odberateľa
  `delivered_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,  -- už vydané odberateľovi
  `unit_id`           INT UNSIGNED NOT NULL,
  `unit_factor` DECIMAL(18,6) NOT NULL DEFAULT 1,     -- koľko evidenčných MJ je v objednávacej
  `unit_price`        DECIMAL(15,4) NOT NULL DEFAULT 0,
  `discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0,
  `vat_rate`          DECIMAL(5,2)  NOT NULL DEFAULT 23.00,
  `line_total`        DECIMAL(15,2) NOT NULL DEFAULT 0,
  `note`              VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_oi_order` (`order_id`,`line_no`),
  KEY `idx_oi_product` (`product_id`),
  CONSTRAINT `fk_oi_order`   FOREIGN KEY (`order_id`)   REFERENCES `orders`(`id`)   ON DELETE CASCADE,
  CONSTRAINT `fk_oi_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_oi_unit`    FOREIGN KEY (`unit_id`)    REFERENCES `units`(`id`)    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inventories` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `warehouse_id`   INT UNSIGNED NOT NULL,
  `number`         VARCHAR(30)  NOT NULL,
  `name`           VARCHAR(120) NOT NULL,
  `status`         ENUM('OPEN','COUNTING','CLOSED','CANCELLED') NOT NULL DEFAULT 'OPEN',
  `is_blind`       TINYINT(1)   NOT NULL DEFAULT 0,   -- 1 = počítajúci nevidí systémový stav
  `scope`       ENUM('FULL','ZONE','RACK','CATEGORY','ABC') NOT NULL DEFAULT 'FULL',
  `scope_value` VARCHAR(60) NOT NULL DEFAULT '',
  `cycle_days`  INT NOT NULL DEFAULT 0,
  `recount_other` TINYINT(1) NOT NULL DEFAULT 1,   -- rozdiely musí prepočítať iný človek než prvý počet
  `inventory_date` DATE         NOT NULL,
  `note`           TEXT             NULL,
  `document_id`    INT UNSIGNED     NULL DEFAULT NULL,
  `created_by`     INT UNSIGNED NOT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_by`      INT UNSIGNED     NULL DEFAULT NULL,
  `closed_at`      DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inv_number` (`company_id`,`number`),
  KEY `idx_inv_wh` (`warehouse_id`),
  KEY `idx_inv_user` (`created_by`),
  KEY `idx_inv_doc` (`document_id`),
  CONSTRAINT `fk_inv_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_inv_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_inv_user`    FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inventory_items` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `inventory_id`        INT UNSIGNED NOT NULL,
  `product_id`          INT UNSIGNED NOT NULL,
  `location_id`         INT UNSIGNED NOT NULL DEFAULT 0,
  `batch_no`            VARCHAR(50)  NOT NULL DEFAULT '',
  `system_quantity`     DECIMAL(15,3) NOT NULL DEFAULT 0,
  `counted_quantity`    DECIMAL(15,3) NOT NULL DEFAULT 0,
  `difference_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `unit_price`          DECIMAL(15,4) NOT NULL DEFAULT 0,
  `difference_value`    DECIMAL(15,2) NOT NULL DEFAULT 0,
  `is_counted`          TINYINT(1)   NOT NULL DEFAULT 0,
  `counted_by`          INT UNSIGNED     NULL DEFAULT NULL,
  `counted_at`          DATETIME         NULL DEFAULT NULL,
  `note`                VARCHAR(255) NOT NULL DEFAULT '',
  `recount`             TINYINT(1)   NOT NULL DEFAULT 0,   -- 1 = čaká na prepočítanie, 2 = prepočítané
  `first_quantity`      DECIMAL(15,3)    NULL DEFAULT NULL, -- 1. napočítané množstvo pred prepočítaním
  `first_by`            INT UNSIGNED     NULL DEFAULT NULL, -- kto počítal prvýkrát
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invitem` (`inventory_id`,`product_id`,`location_id`,`batch_no`),
  KEY `idx_ii_prod` (`product_id`),
  CONSTRAINT `fk_ii_inv`  FOREIGN KEY (`inventory_id`) REFERENCES `inventories`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ii_prod` FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `usage_counters` (
  `ckey` VARCHAR(40)     NOT NULL,
  `n`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`ckey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `scan_tokens` (
  `token`      CHAR(16)     NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token`),
  KEY `idx_st_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_slovak_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `user_id`     INT UNSIGNED     NULL DEFAULT NULL,
  `username`    VARCHAR(60)  NOT NULL DEFAULT '',
  `entity_type` VARCHAR(40)  NOT NULL,
  `entity_id`   INT UNSIGNED NOT NULL DEFAULT 0,
  `action`      VARCHAR(30)  NOT NULL,
  `description` VARCHAR(500) NOT NULL DEFAULT '',
  `ip_address`  VARCHAR(45)  NOT NULL DEFAULT '',
  `user_agent`  VARCHAR(255) NOT NULL DEFAULT '',
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_company` (`company_id`,`created_at`),
  KEY `idx_audit_entity`  (`entity_type`,`entity_id`),
  KEY `idx_audit_user`    (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `currencies` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `code`       VARCHAR(3)   NOT NULL,            -- EUR, CZK, USD…
  `name`       VARCHAR(60)  NOT NULL,            -- Euro, Česká koruna
  `symbol`     VARCHAR(6)   NOT NULL DEFAULT '', -- €, Kč, $
  `decimals`   TINYINT      NOT NULL DEFAULT 2,  -- na koľko miest sa zaokrúhľuje
  `unit`       DECIMAL(12,4) NOT NULL DEFAULT 1, -- kurz je za koľko jednotiek (napr. 100 HUF)
  `is_home`    TINYINT(1)   NOT NULL DEFAULT 0,  -- domáca mena účtovnej jednotky
  `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order` INT          NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cur_code` (`company_id`,`code`),
  KEY `idx_cur_home` (`company_id`,`is_home`),
  CONSTRAINT `fk_cur_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `exchange_rates` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED NOT NULL,
  `currency_id` INT UNSIGNED NOT NULL,
  `valid_from`  DATE         NOT NULL,
  `rate`        DECIMAL(18,6) NOT NULL,          -- koľko domácej meny za `unit` cudzej
  `note`        VARCHAR(100) NOT NULL DEFAULT '',
  `created_by`  INT UNSIGNED     NULL DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rate` (`currency_id`,`valid_from`),
  KEY `idx_rate_look` (`company_id`,`currency_id`,`valid_from`),
  CONSTRAINT `fk_rate_company`  FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_rate_currency` FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `unit_conversions` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED     NULL DEFAULT NULL,  -- NULL = platí pre všetky karty
  `unit_id`    INT UNSIGNED NOT NULL,               -- cudzia jednotka (kartón, paleta)
  `base_unit_id` INT UNSIGNED   NULL DEFAULT NULL,  -- evidenčná jednotka (pri všeobecnom prepočte)
  `factor`     DECIMAL(18,6) NOT NULL,              -- koľko evidenčných = 1 cudzia
  `ean`        VARCHAR(20)      NULL DEFAULT NULL,  -- čiarový kód balenia
  `weight_kg`  DECIMAL(12,3) NOT NULL DEFAULT 0,
  `volume_m3`  DECIMAL(12,4) NOT NULL DEFAULT 0,
  `use_purchase` TINYINT(1) NOT NULL DEFAULT 0,     -- predvolená pri objednávaní
  `use_sale`     TINYINT(1) NOT NULL DEFAULT 0,     -- predvolená pri predaji
  `use_stock`    TINYINT(1) NOT NULL DEFAULT 0,     -- predvolená pri skladovaní
  `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_conv` (`company_id`,`product_id`,`unit_id`),
  KEY `idx_conv_prod` (`product_id`),
  KEY `idx_conv_ean`  (`company_id`,`ean`),
  CONSTRAINT `fk_conv_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_conv_prod`    FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_conv_unit`    FOREIGN KEY (`unit_id`)    REFERENCES `units`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_conv_base`    FOREIGN KEY (`base_unit_id`) REFERENCES `units`(`id`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `price_levels` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED NOT NULL,
  `code`        VARCHAR(20)  NOT NULL,
  `name`        VARCHAR(80)  NOT NULL,
  `kind`        ENUM('FIXED','MARGIN','DISCOUNT') NOT NULL DEFAULT 'FIXED',
  --   FIXED     cena sa zadáva ručne
  --   MARGIN    cena = nákupná cena + marža %
  --   DISCOUNT  cena = základná predajná cena − zľava %
  `value`       DECIMAL(9,4) NOT NULL DEFAULT 0,   -- marža alebo zľava v %
  `currency_id` INT UNSIGNED     NULL DEFAULT NULL,
  `with_vat`    TINYINT(1)   NOT NULL DEFAULT 0,   -- ceny sú vrátane DPH
  `rounding`    DECIMAL(9,4) NOT NULL DEFAULT 0,   -- zaokrúhliť na (0 = nezaokrúhľovať)
  `is_default`  TINYINT(1)   NOT NULL DEFAULT 0,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order`  INT          NOT NULL DEFAULT 0,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_plev_code` (`company_id`,`code`),
  CONSTRAINT `fk_plev_company`  FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_plev_currency` FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_prices` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `product_id`     INT UNSIGNED NOT NULL,
  `price_level_id` INT UNSIGNED NOT NULL,
  `price`          DECIMAL(15,4) NOT NULL DEFAULT 0,
  `min_quantity`   DECIMAL(15,3) NOT NULL DEFAULT 0,  -- množstevná zľava od
  `valid_from`     DATE             NULL DEFAULT NULL,
  `valid_to`       DATE             NULL DEFAULT NULL,
  `is_action`      TINYINT(1)   NOT NULL DEFAULT 0,   -- akcia (prebije bežnú cenu)
  `note`           VARCHAR(100) NOT NULL DEFAULT '',
  `created_by`     INT UNSIGNED     NULL DEFAULT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pp_look` (`company_id`,`product_id`,`price_level_id`,`valid_from`),
  KEY `idx_pp_level` (`price_level_id`),
  CONSTRAINT `fk_pp_company` FOREIGN KEY (`company_id`)     REFERENCES `companies`(`id`)    ON DELETE CASCADE,
  CONSTRAINT `fk_pp_prod`    FOREIGN KEY (`product_id`)     REFERENCES `products`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_pp_level`   FOREIGN KEY (`price_level_id`) REFERENCES `price_levels`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_layers` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `warehouse_id` INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `batch_no`     VARCHAR(50)  NOT NULL DEFAULT '',
  `quantity`     DECIMAL(15,3) NOT NULL DEFAULT 0,   -- koľko z vrstvy ešte zostáva
  `orig_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `unit_cost`    DECIMAL(15,4) NOT NULL DEFAULT 0,   -- obstarávacia cena za MJ
  `received_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `document_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `is_closed`    TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_layer_fifo` (`company_id`,`warehouse_id`,`product_id`,`is_closed`,`received_at`),
  KEY `idx_layer_doc`  (`document_id`),
  CONSTRAINT `fk_layer_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_layer_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_layer_prod`    FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `landed_costs` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED NOT NULL,
  `document_id` INT UNSIGNED NOT NULL,
  `kind`        ENUM('TRANSPORT','CUSTOMS','PACKAGING','INSURANCE','OTHER') NOT NULL DEFAULT 'TRANSPORT',
  `description` VARCHAR(120) NOT NULL DEFAULT '',
  `partner_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `amount`      DECIMAL(15,2) NOT NULL DEFAULT 0,
  `currency_id` INT UNSIGNED     NULL DEFAULT NULL,
  `exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1,
  `split_by`    ENUM('VALUE','QUANTITY','WEIGHT','VOLUME') NOT NULL DEFAULT 'VALUE',
  `is_applied`  TINYINT(1)   NOT NULL DEFAULT 0,
  `created_by`  INT UNSIGNED     NULL DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lc_doc` (`document_id`),
  CONSTRAINT `fk_lc_company` FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lc_doc`     FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `attachments` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `entity`     VARCHAR(20)  NOT NULL,            -- DOCUMENT, PRODUCT, PARTNER, ORDER
  `entity_id`  INT UNSIGNED NOT NULL,
  `file_name`  VARCHAR(200) NOT NULL,            -- pôvodný názov
  `stored_name` VARCHAR(100) NOT NULL,           -- názov v storage/attachments
  `mime_type`  VARCHAR(100) NOT NULL DEFAULT '',
  `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
  `note`       VARCHAR(200) NOT NULL DEFAULT '',
  `created_by` INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_att_entity` (`company_id`,`entity`,`entity_id`),
  CONSTRAINT `fk_att_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_att_user`    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `comments` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `entity`     VARCHAR(20)  NOT NULL,
  `entity_id`  INT UNSIGNED NOT NULL,
  `body`       TEXT         NOT NULL,
  `is_pinned`  TINYINT(1)   NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `edited_at`  DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_com_entity` (`company_id`,`entity`,`entity_id`,`created_at`),
  CONSTRAINT `fk_com_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_com_user`    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
  `skey`       VARCHAR(80)  NOT NULL,
  `svalue`     MEDIUMTEXT   NOT NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_settings` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `company_id` INT UNSIGNED NOT NULL,
  `skey`       VARCHAR(120) NOT NULL,
  `svalue`     MEDIUMTEXT   NOT NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_us` (`user_id`, `company_id`, `skey`),
  KEY `idx_us_company` (`company_id`),
  CONSTRAINT `fk_us_user`    FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_us_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `saved_views` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `page`       VARCHAR(40)  NOT NULL,            -- routa obrazovky
  `grid_index` TINYINT      NOT NULL DEFAULT 0,
  `name`       VARCHAR(80)  NOT NULL,
  `config`     TEXT         NOT NULL,            -- JSON: stĺpce, triedenie, filtre
  `is_shared`  TINYINT(1)   NOT NULL DEFAULT 0,  -- 0 len ja, 1 všetci, 2 vybraní
  `is_default` TINYINT(1)   NOT NULL DEFAULT 0,  -- nastaví sa po otvorení
  `owner_id`   INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sv_look` (`company_id`,`page`,`grid_index`),
  CONSTRAINT `fk_sv_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sv_owner`   FOREIGN KEY (`owner_id`)   REFERENCES `users`(`id`)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `saved_view_users` (
  `view_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`view_id`,`user_id`),
  KEY `idx_svu_user` (`user_id`),
  CONSTRAINT `fk_svu_view` FOREIGN KEY (`view_id`) REFERENCES `saved_views`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_svu_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `carriers` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `code`         VARCHAR(20)  NOT NULL,
  `name`         VARCHAR(120) NOT NULL,
  `tracking_url` VARCHAR(255) NOT NULL DEFAULT '',   -- napr. https://…/{t}
  `phone`        VARCHAR(40)  NOT NULL DEFAULT '',
  `note`         VARCHAR(200) NOT NULL DEFAULT '',
  `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_carrier` (`company_id`,`code`),
  CONSTRAINT `fk_carrier_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shipments` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `warehouse_id`   INT UNSIGNED NOT NULL,
  `number`         VARCHAR(20)  NOT NULL,           -- Z2026/0014
  `year_part`      SMALLINT UNSIGNED NOT NULL,
  `year_seq`       INT UNSIGNED NOT NULL,
  `partner_id`     INT UNSIGNED NOT NULL,
  `carrier_id`     INT UNSIGNED     NULL DEFAULT NULL,
  `status`         ENUM('NEW','PACKED','SHIPPED','CANCELLED') NOT NULL DEFAULT 'NEW',
  `tracking_no`    VARCHAR(60)  NOT NULL DEFAULT '',
  `package_count`  INT UNSIGNED NOT NULL DEFAULT 0,
  `weight_kg`      DECIMAL(12,3) NOT NULL DEFAULT 0,   -- skutočná, zadá balič
  `calc_weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0,   -- dopočítaná z kariet
  `doc_count`      INT UNSIGNED NOT NULL DEFAULT 0,
  `total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `total_value`    DECIMAL(15,2) NOT NULL DEFAULT 0,
  `ship_date`      DATE             NULL DEFAULT NULL,
  `note`           VARCHAR(300) NOT NULL DEFAULT '',
  `created_by`     INT UNSIGNED NOT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `packed_by`      INT UNSIGNED     NULL DEFAULT NULL,
  `packed_at`      DATETIME         NULL DEFAULT NULL,
  `shipped_by`     INT UNSIGNED     NULL DEFAULT NULL,
  `shipped_at`     DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ship_no` (`company_id`,`number`),
  KEY `idx_ship_open` (`company_id`,`status`,`ship_date`),
  KEY `idx_ship_track` (`company_id`,`tracking_no`),
  CONSTRAINT `fk_ship_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ship_partner` FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shipment_documents` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shipment_id` INT UNSIGNED NOT NULL,
  `document_id` INT UNSIGNED NOT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sd` (`shipment_id`,`document_id`),
  KEY `idx_sd_doc` (`document_id`),
  CONSTRAINT `fk_sd_ship` FOREIGN KEY (`shipment_id`) REFERENCES `shipments`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sd_doc`  FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_components` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`           INT UNSIGNED NOT NULL,
  `parent_product_id`    INT UNSIGNED NOT NULL,
  `component_product_id` INT UNSIGNED NOT NULL,
  `quantity`             DECIMAL(15,3) NOT NULL DEFAULT 1,
  `note`                 VARCHAR(120) NOT NULL DEFAULT '',
  `sort_order`           INT UNSIGNED NOT NULL DEFAULT 10,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc` (`parent_product_id`,`component_product_id`),
  KEY `idx_pc_comp` (`component_product_id`),
  CONSTRAINT `fk_pc_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pc_parent`  FOREIGN KEY (`parent_product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pc_comp`    FOREIGN KEY (`component_product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kit_operations` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`      INT UNSIGNED NOT NULL,
  `warehouse_id`    INT UNSIGNED NOT NULL,
  `product_id`      INT UNSIGNED NOT NULL,
  `quantity`        DECIMAL(15,3) NOT NULL DEFAULT 0,
  `direction`       ENUM('ASSEMBLE','DISASSEMBLE') NOT NULL DEFAULT 'ASSEMBLE',
  `out_document_id` INT UNSIGNED     NULL DEFAULT NULL,
  `in_document_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `total_value`     DECIMAL(15,2) NOT NULL DEFAULT 0,
  `note`            VARCHAR(200) NOT NULL DEFAULT '',
  `created_by`      INT UNSIGNED NOT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ko_look` (`company_id`,`warehouse_id`,`created_at`),
  KEY `idx_ko_prod` (`product_id`),
  CONSTRAINT `fk_ko_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ko_prod`    FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `serial_numbers` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`      INT UNSIGNED NOT NULL,
  `product_id`      INT UNSIGNED NOT NULL,
  `serial_no`       VARCHAR(60)  NOT NULL,
  `status`          ENUM('IN_STOCK','SHIPPED','SCRAPPED') NOT NULL DEFAULT 'IN_STOCK',
  `warehouse_id`    INT UNSIGNED NOT NULL DEFAULT 0,
  `location_id`     INT UNSIGNED NOT NULL DEFAULT 0,
  `batch_no`        VARCHAR(50)  NOT NULL DEFAULT '',
  `in_document_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `in_date`         DATE             NULL DEFAULT NULL,
  `out_document_id` INT UNSIGNED     NULL DEFAULT NULL,
  `out_date`        DATE             NULL DEFAULT NULL,
  `note`            VARCHAR(200) NOT NULL DEFAULT '',
  `created_by`      INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sn` (`company_id`,`product_id`,`serial_no`),
  KEY `idx_sn_look` (`company_id`,`serial_no`),
  KEY `idx_sn_stock` (`company_id`,`status`,`warehouse_id`),
  CONSTRAINT `fk_sn_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sn_prod`    FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `document_item_serials` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id`      INT UNSIGNED NOT NULL,
  `document_item_id` INT UNSIGNED NOT NULL,
  `serial_id`        INT UNSIGNED     NULL DEFAULT NULL,
  `serial_no`        VARCHAR(60)  NOT NULL,
  `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dis` (`document_item_id`,`serial_no`),
  KEY `idx_dis_doc` (`document_id`),
  KEY `idx_dis_sn` (`serial_no`),
  CONSTRAINT `fk_dis_doc`  FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_dis_item` FOREIGN KEY (`document_item_id`) REFERENCES `document_items`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `claims` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `number`         VARCHAR(20)  NOT NULL,          -- 2026/014
  `year_part`      SMALLINT UNSIGNED NOT NULL,
  `year_seq`       INT UNSIGNED NOT NULL,
  `kind`           ENUM('CUSTOMER','SUPPLIER') NOT NULL DEFAULT 'CUSTOMER',
  `partner_id`     INT UNSIGNED NOT NULL,
  `warehouse_id`   INT UNSIGNED NOT NULL,
  `status`         ENUM('NEW','REVIEW','APPROVED','REJECTED','CLOSED','CANCELLED')
                   NOT NULL DEFAULT 'NEW',
  `resolution`     ENUM('','STOCK','WRITE_OFF','TO_SUPPLIER','TO_CUSTOMER',
                        'CREDIT','REPAIR','REPLACE') NOT NULL DEFAULT '',
  `reason`         VARCHAR(200) NOT NULL DEFAULT '',
  `claim_date`     DATE         NOT NULL,
  `ext_number`     VARCHAR(40)  NOT NULL DEFAULT '',   -- číslo u partnera
  `item_count`     INT UNSIGNED NOT NULL DEFAULT 0,
  `total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0,
  `total_value`    DECIMAL(15,2) NOT NULL DEFAULT 0,
  `note`           VARCHAR(500) NOT NULL DEFAULT '',
  `close_note`     VARCHAR(500) NOT NULL DEFAULT '',
  `created_by`     INT UNSIGNED NOT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_by`      INT UNSIGNED     NULL DEFAULT NULL,
  `closed_at`      DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_claim_no` (`company_id`,`number`),
  KEY `idx_claim_open` (`company_id`,`status`,`claim_date`),
  KEY `idx_claim_partner` (`partner_id`),
  CONSTRAINT `fk_claim_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_claim_partner` FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `claim_items` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `claim_id`    INT UNSIGNED NOT NULL,
  `line_no`     INT UNSIGNED NOT NULL DEFAULT 1,
  `product_id`  INT UNSIGNED NOT NULL,
  `location_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `batch_no`    VARCHAR(50)  NOT NULL DEFAULT '',
  `quantity`    DECIMAL(15,3) NOT NULL DEFAULT 0,
  `unit_price`  DECIMAL(15,4) NOT NULL DEFAULT 0,
  `defect`      VARCHAR(200) NOT NULL DEFAULT '',   -- čo tomu je
  PRIMARY KEY (`id`),
  KEY `idx_ci_claim` (`claim_id`),
  CONSTRAINT `fk_ci_claim` FOREIGN KEY (`claim_id`) REFERENCES `claims`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ci_prod`  FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `stock_blocks` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `warehouse_id` INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `location_id`  INT UNSIGNED NOT NULL DEFAULT 0,
  `batch_no`     VARCHAR(50)  NOT NULL DEFAULT '',
  `quantity`     DECIMAL(15,3) NOT NULL DEFAULT 0,
  `kind`         ENUM('QUARANTINE','DAMAGED','HOLD','EXPIRED','RECALL') NOT NULL DEFAULT 'QUARANTINE',
  `reason`       VARCHAR(200) NOT NULL DEFAULT '',
  `status`       ENUM('ACTIVE','RELEASED','WRITTEN_OFF') NOT NULL DEFAULT 'ACTIVE',
  -- Reklamácia, kvôli ktorej tovar leží v karanténe. Väzba cez číslo
  -- v texte dôvodu sa dala prepísať a blokovanie sa od reklamácie
  -- natrvalo odpojilo – preto je tu riadne pole.
  `claim_id`     INT UNSIGNED     NULL DEFAULT NULL,
  `document_id`  INT UNSIGNED     NULL DEFAULT NULL,   -- výdajka pri odpise
  `created_by`   INT UNSIGNED NOT NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_by`    INT UNSIGNED     NULL DEFAULT NULL,
  `closed_at`    DATETIME         NULL DEFAULT NULL,
  `close_note`   VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_sb_look` (`company_id`,`warehouse_id`,`product_id`,`status`),
  KEY `idx_sb_status` (`company_id`,`status`,`created_at`),
  KEY `idx_sb_claim`  (`claim_id`),
  CONSTRAINT `fk_sb_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sb_prod`    FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pick_waves` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `warehouse_id` INT UNSIGNED NOT NULL,
  `number`       VARCHAR(30)  NOT NULL,
  `status`       ENUM('OPEN','PICKING','DONE','CANCELLED') NOT NULL DEFAULT 'OPEN',
  `strategy`     ENUM('BY_LOCATION','BY_DOCUMENT','BY_PRODUCT') NOT NULL DEFAULT 'BY_LOCATION',
  `doc_count`    INT          NOT NULL DEFAULT 0,
  `line_count`   INT          NOT NULL DEFAULT 0,
  `assigned_to`  INT UNSIGNED     NULL DEFAULT NULL,
  `created_by`   INT UNSIGNED NOT NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at`   DATETIME         NULL DEFAULT NULL,
  `closed_at`    DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wave_number` (`company_id`,`number`),
  KEY `idx_wave_status` (`company_id`,`status`),
  CONSTRAINT `fk_wave_company` FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_wave_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pallets` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `sscc`         VARCHAR(18)  NOT NULL,          -- 18-miestny kód palety
  `warehouse_id` INT UNSIGNED     NULL DEFAULT NULL,
  `location_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `document_id`  INT UNSIGNED     NULL DEFAULT NULL,
  `status`       ENUM('OPEN','CLOSED','SHIPPED') NOT NULL DEFAULT 'OPEN',
  `weight_kg`    DECIMAL(12,3) NOT NULL DEFAULT 0,
  `note`         VARCHAR(120) NOT NULL DEFAULT '',
  `created_by`   INT UNSIGNED NOT NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pallet_sscc` (`company_id`,`sscc`),
  KEY `idx_pallet_loc` (`location_id`),
  CONSTRAINT `fk_pallet_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pallet_items` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pallet_id`  INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `batch_no`   VARCHAR(50)  NOT NULL DEFAULT '',
  `quantity`   DECIMAL(15,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pi_pallet` (`pallet_id`),
  CONSTRAINT `fk_pi_pallet` FOREIGN KEY (`pallet_id`)  REFERENCES `pallets`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_pi_prod`   FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
--  2. DOROVNANIE EXISTUJÚCEJ DATABÁZY
--     Každý stĺpec, index a cudzí kľúč zo schémy. Čo už je na mieste,
--     sa preskočí.
-- =====================================================================

-- companies
CALL wms_add_column('companies', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('companies', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `id`');
CALL wms_set_column('companies', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('companies', 'name', '`name` VARCHAR(150) NOT NULL AFTER `code`');
CALL wms_set_column('companies', 'name', 'VARCHAR(150)', 'VARCHAR(150) NOT NULL');
CALL wms_add_column('companies', 'ico', '`ico` VARCHAR(20)      NULL AFTER `name`');
CALL wms_set_column('companies', 'ico', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('companies', 'dic', '`dic` VARCHAR(20)      NULL AFTER `ico`');
CALL wms_set_column('companies', 'dic', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('companies', 'ic_dph', '`ic_dph` VARCHAR(20)      NULL AFTER `dic`');
CALL wms_set_column('companies', 'ic_dph', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('companies', 'street', '`street` VARCHAR(150)     NULL AFTER `ic_dph`');
CALL wms_set_column('companies', 'street', 'VARCHAR(150)', 'VARCHAR(150)     NULL');
CALL wms_add_column('companies', 'city', '`city` VARCHAR(100)     NULL AFTER `street`');
CALL wms_set_column('companies', 'city', 'VARCHAR(100)', 'VARCHAR(100)     NULL');
CALL wms_add_column('companies', 'zip', '`zip` VARCHAR(10)      NULL AFTER `city`');
CALL wms_set_column('companies', 'zip', 'VARCHAR(10)', 'VARCHAR(10)      NULL');
CALL wms_add_column('companies', 'country', '`country` VARCHAR(60)  NOT NULL DEFAULT ''Slovensko'' AFTER `zip`');
CALL wms_set_column('companies', 'country', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''Slovensko''');
CALL wms_add_column('companies', 'phone', '`phone` VARCHAR(40)      NULL AFTER `country`');
CALL wms_set_column('companies', 'phone', 'VARCHAR(40)', 'VARCHAR(40)      NULL');
CALL wms_add_column('companies', 'email', '`email` VARCHAR(120)     NULL AFTER `phone`');
CALL wms_set_column('companies', 'email', 'VARCHAR(120)', 'VARCHAR(120)     NULL');
CALL wms_add_column('companies', 'currency', '`currency` VARCHAR(3)   NOT NULL DEFAULT ''EUR'' AFTER `email`');
CALL wms_set_column('companies', 'currency', 'VARCHAR(3)', 'VARCHAR(3)   NOT NULL DEFAULT ''EUR''');
CALL wms_add_column('companies', 'valuation_method', '`valuation_method` ENUM(''AVG'',''FIFO'') NOT NULL DEFAULT ''AVG'' AFTER `currency`');
CALL wms_set_column('companies', 'valuation_method', 'ENUM(''AVG'',''FIFO'')', 'ENUM(''AVG'',''FIFO'') NOT NULL DEFAULT ''AVG''');
CALL wms_add_column('companies', 'home_currency_id', '`home_currency_id` INT UNSIGNED NULL DEFAULT NULL AFTER `valuation_method`');
CALL wms_add_column('companies', 'gs1_prefix', '`gs1_prefix` VARCHAR(10) NOT NULL DEFAULT '''' AFTER `home_currency_id`');
CALL wms_set_column('companies', 'gs1_prefix', 'VARCHAR(10)', 'VARCHAR(10) NOT NULL DEFAULT ''''');
CALL wms_add_column('companies', 'ean_counter', '`ean_counter` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `gs1_prefix`');
CALL wms_add_column('companies', 'sscc_counter', '`sscc_counter` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `ean_counter`');
CALL wms_add_column('companies', 'locked_until', '`locked_until` DATE            NULL DEFAULT NULL AFTER `sscc_counter`');
CALL wms_add_column('companies', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `locked_until`');
CALL wms_add_column('companies', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_column('companies', 'updated_at', '`updated_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_index('companies', 'uq_companies_code', 'UNIQUE KEY `uq_companies_code` (`code`)');

-- users
CALL wms_add_column('users', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('users', 'username', '`username` VARCHAR(60)  NOT NULL AFTER `id`');
CALL wms_set_column('users', 'username', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL');
CALL wms_add_column('users', 'email', '`email` VARCHAR(120) NOT NULL AFTER `username`');
CALL wms_set_column('users', 'email', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('users', 'password_hash', '`password_hash` VARCHAR(255) NOT NULL AFTER `email`');
CALL wms_set_column('users', 'password_hash', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL');
CALL wms_add_column('users', 'scan_pin_hash', '`scan_pin_hash` VARCHAR(255)     NULL DEFAULT NULL AFTER `password_hash`');
CALL wms_set_column('users', 'scan_pin_hash', 'VARCHAR(255)', 'VARCHAR(255)     NULL DEFAULT NULL');
CALL wms_add_column('users', 'scan_pin_fails', '`scan_pin_fails` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `scan_pin_hash`');
CALL wms_add_column('users', 'full_name', '`full_name` VARCHAR(120) NOT NULL AFTER `scan_pin_fails`');
CALL wms_set_column('users', 'full_name', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('users', 'phone', '`phone` VARCHAR(40)      NULL AFTER `full_name`');
CALL wms_set_column('users', 'phone', 'VARCHAR(40)', 'VARCHAR(40)      NULL');
CALL wms_add_column('users', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `phone`');
CALL wms_add_column('users', 'is_superadmin', '`is_superadmin` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `is_active`');
CALL wms_add_column('users', 'last_login_at', '`last_login_at` DATETIME         NULL DEFAULT NULL AFTER `is_superadmin`');
CALL wms_add_column('users', 'failed_logins', '`failed_logins` INT          NOT NULL DEFAULT 0 AFTER `last_login_at`');
CALL wms_add_column('users', 'locked_until', '`locked_until` DATETIME         NULL DEFAULT NULL AFTER `failed_logins`');
CALL wms_add_column('users', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `locked_until`');
CALL wms_add_column('users', 'updated_at', '`updated_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_index('users', 'uq_users_username', 'UNIQUE KEY `uq_users_username` (`username`)');
CALL wms_add_index('users', 'uq_users_email', 'UNIQUE KEY `uq_users_email` (`email`)');

-- roles
CALL wms_add_column('roles', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('roles', 'company_id', '`company_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `id`');
CALL wms_add_column('roles', 'code', '`code` VARCHAR(30)  NOT NULL AFTER `company_id`');
CALL wms_set_column('roles', 'code', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('roles', 'name', '`name` VARCHAR(80)  NOT NULL AFTER `code`');
CALL wms_set_column('roles', 'name', 'VARCHAR(80)', 'VARCHAR(80)  NOT NULL');
CALL wms_add_column('roles', 'description', '`description` VARCHAR(255)     NULL AFTER `name`');
CALL wms_set_column('roles', 'description', 'VARCHAR(255)', 'VARCHAR(255)     NULL');
CALL wms_add_column('roles', 'is_system', '`is_system` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `description`');
CALL wms_add_column('roles', 'perms_version', '`perms_version` INT        NOT NULL DEFAULT 1 AFTER `is_system`');
CALL wms_add_column('roles', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `perms_version`');
CALL wms_add_index('roles', 'uq_roles_code', 'UNIQUE KEY `uq_roles_code` (`company_id`,`code`)');
CALL wms_add_fk('roles', 'fk_roles_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- permissions
CALL wms_add_column('permissions', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('permissions', 'code', '`code` VARCHAR(60)  NOT NULL AFTER `id`');
CALL wms_set_column('permissions', 'code', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL');
CALL wms_add_column('permissions', 'name', '`name` VARCHAR(120) NOT NULL AFTER `code`');
CALL wms_set_column('permissions', 'name', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('permissions', 'module', '`module` VARCHAR(40)  NOT NULL AFTER `name`');
CALL wms_set_column('permissions', 'module', 'VARCHAR(40)', 'VARCHAR(40)  NOT NULL');
CALL wms_add_column('permissions', 'description', '`description` VARCHAR(255)     NULL AFTER `module`');
CALL wms_set_column('permissions', 'description', 'VARCHAR(255)', 'VARCHAR(255)     NULL');
CALL wms_add_index('permissions', 'uq_permissions_code', 'UNIQUE KEY `uq_permissions_code` (`code`)');

-- role_permissions
CALL wms_add_column('role_permissions', 'role_id', '`role_id` INT UNSIGNED NOT NULL FIRST');
CALL wms_add_column('role_permissions', 'permission_id', '`permission_id` INT UNSIGNED NOT NULL AFTER `role_id`');
CALL wms_add_index('role_permissions', 'idx_rp_perm', 'KEY `idx_rp_perm` (`permission_id`)');
CALL wms_add_fk('role_permissions', 'fk_rp_role', 'FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('role_permissions', 'fk_rp_perm', 'FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE');

-- user_companies
CALL wms_add_column('user_companies', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('user_companies', 'user_id', '`user_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('user_companies', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `user_id`');
CALL wms_add_column('user_companies', 'role_id', '`role_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('user_companies', 'is_default', '`is_default` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `role_id`');
CALL wms_add_column('user_companies', 'restrict_warehouses', '`restrict_warehouses` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_default`');
CALL wms_add_column('user_companies', 'last_warehouse_id', '`last_warehouse_id` INT UNSIGNED NULL DEFAULT NULL AFTER `restrict_warehouses`');
CALL wms_add_column('user_companies', 'scan_rights', '`scan_rights` VARCHAR(40) NULL DEFAULT NULL AFTER `last_warehouse_id`');
CALL wms_set_column('user_companies', 'scan_rights', 'VARCHAR(40)', 'VARCHAR(40) NULL DEFAULT NULL');
CALL wms_add_column('user_companies', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `scan_rights`');
CALL wms_add_index('user_companies', 'uq_uc', 'UNIQUE KEY `uq_uc` (`user_id`,`company_id`)');
CALL wms_add_index('user_companies', 'idx_uc_company', 'KEY `idx_uc_company` (`company_id`)');
CALL wms_add_index('user_companies', 'idx_uc_role', 'KEY `idx_uc_role` (`role_id`)');
CALL wms_add_fk('user_companies', 'fk_uc_user', 'FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)     ON DELETE CASCADE');
CALL wms_add_fk('user_companies', 'fk_uc_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('user_companies', 'fk_uc_role', 'FOREIGN KEY (`role_id`)    REFERENCES `roles`(`id`)     ON DELETE RESTRICT');

-- warehouses
CALL wms_add_column('warehouses', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('warehouses', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('warehouses', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('warehouses', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('warehouses', 'name', '`name` VARCHAR(120) NOT NULL AFTER `code`');
CALL wms_set_column('warehouses', 'name', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('warehouses', 'street', '`street` VARCHAR(150)     NULL AFTER `name`');
CALL wms_set_column('warehouses', 'street', 'VARCHAR(150)', 'VARCHAR(150)     NULL');
CALL wms_add_column('warehouses', 'city', '`city` VARCHAR(100)     NULL AFTER `street`');
CALL wms_set_column('warehouses', 'city', 'VARCHAR(100)', 'VARCHAR(100)     NULL');
CALL wms_add_column('warehouses', 'zip', '`zip` VARCHAR(10)      NULL AFTER `city`');
CALL wms_set_column('warehouses', 'zip', 'VARCHAR(10)', 'VARCHAR(10)      NULL');
CALL wms_add_column('warehouses', 'is_default', '`is_default` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `zip`');
CALL wms_add_column('warehouses', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `is_default`');
CALL wms_add_column('warehouses', 'sort_order', '`sort_order` INT NOT NULL DEFAULT 0 AFTER `is_active`');
CALL wms_add_column('warehouses', 'max_scanners', '`max_scanners` INT UNSIGNED NULL DEFAULT NULL AFTER `sort_order`');
CALL wms_add_column('warehouses', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `max_scanners`');
CALL wms_add_index('warehouses', 'uq_wh_code', 'UNIQUE KEY `uq_wh_code` (`company_id`,`code`)');
CALL wms_add_fk('warehouses', 'fk_wh_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- locations
CALL wms_add_column('locations', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('locations', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('locations', 'code', '`code` VARCHAR(30)  NOT NULL AFTER `warehouse_id`');
CALL wms_set_column('locations', 'code', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('locations', 'name', '`name` VARCHAR(120)     NULL AFTER `code`');
CALL wms_set_column('locations', 'name', 'VARCHAR(120)', 'VARCHAR(120)     NULL');
CALL wms_add_column('locations', 'zone', '`zone` VARCHAR(30)      NULL AFTER `name`');
CALL wms_set_column('locations', 'zone', 'VARCHAR(30)', 'VARCHAR(30)      NULL');
CALL wms_add_column('locations', 'rack', '`rack` VARCHAR(30)      NULL AFTER `zone`');
CALL wms_set_column('locations', 'rack', 'VARCHAR(30)', 'VARCHAR(30)      NULL');
CALL wms_add_column('locations', 'shelf_level', '`shelf_level` VARCHAR(30)      NULL AFTER `rack`');
CALL wms_set_column('locations', 'shelf_level', 'VARCHAR(30)', 'VARCHAR(30)      NULL');
CALL wms_add_column('locations', 'pos_code', '`pos_code` VARCHAR(30)      NULL AFTER `shelf_level`');
CALL wms_set_column('locations', 'pos_code', 'VARCHAR(30)', 'VARCHAR(30)      NULL');
CALL wms_add_column('locations', 'capacity', '`capacity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `pos_code`');
CALL wms_add_column('locations', 'max_weight_kg', '`max_weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `capacity`');
CALL wms_add_column('locations', 'max_volume_m3', '`max_volume_m3` DECIMAL(12,4) NOT NULL DEFAULT 0 AFTER `max_weight_kg`');
CALL wms_add_column('locations', 'capacity_mode', '`capacity_mode` ENUM(''OFF'',''WARN'',''BLOCK'') NOT NULL DEFAULT ''OFF'' AFTER `max_volume_m3`');
CALL wms_set_column('locations', 'capacity_mode', 'ENUM(''OFF'',''WARN'',''BLOCK'')', 'ENUM(''OFF'',''WARN'',''BLOCK'') NOT NULL DEFAULT ''OFF''');
CALL wms_add_column('locations', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `capacity_mode`');
CALL wms_add_column('locations', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_index('locations', 'uq_loc_code', 'UNIQUE KEY `uq_loc_code` (`warehouse_id`,`code`)');
CALL wms_add_index('locations', 'idx_loc_zone', 'KEY `idx_loc_zone` (`warehouse_id`,`zone`)');
CALL wms_add_fk('locations', 'fk_loc_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE');

-- partners
CALL wms_add_column('partners', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('partners', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('partners', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('partners', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('partners', 'name', '`name` VARCHAR(150) NOT NULL AFTER `code`');
CALL wms_set_column('partners', 'name', 'VARCHAR(150)', 'VARCHAR(150) NOT NULL');
CALL wms_add_column('partners', 'partner_type', '`partner_type` ENUM(''SUPPLIER'',''CUSTOMER'',''BOTH'') NOT NULL DEFAULT ''BOTH'' AFTER `name`');
CALL wms_set_column('partners', 'partner_type', 'ENUM(''SUPPLIER'',''CUSTOMER'',''BOTH'')', 'ENUM(''SUPPLIER'',''CUSTOMER'',''BOTH'') NOT NULL DEFAULT ''BOTH''');
CALL wms_add_column('partners', 'price_level_id', '`price_level_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `partner_type`');
CALL wms_add_column('partners', 'discount_pct', '`discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0 AFTER `price_level_id`');
CALL wms_add_column('partners', 'currency_id', '`currency_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `discount_pct`');
CALL wms_add_column('partners', 'ico', '`ico` VARCHAR(20)      NULL AFTER `currency_id`');
CALL wms_set_column('partners', 'ico', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('partners', 'dic', '`dic` VARCHAR(20)      NULL AFTER `ico`');
CALL wms_set_column('partners', 'dic', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('partners', 'ic_dph', '`ic_dph` VARCHAR(20)      NULL AFTER `dic`');
CALL wms_set_column('partners', 'ic_dph', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('partners', 'street', '`street` VARCHAR(150)     NULL AFTER `ic_dph`');
CALL wms_set_column('partners', 'street', 'VARCHAR(150)', 'VARCHAR(150)     NULL');
CALL wms_add_column('partners', 'city', '`city` VARCHAR(100)     NULL AFTER `street`');
CALL wms_set_column('partners', 'city', 'VARCHAR(100)', 'VARCHAR(100)     NULL');
CALL wms_add_column('partners', 'zip', '`zip` VARCHAR(10)      NULL AFTER `city`');
CALL wms_set_column('partners', 'zip', 'VARCHAR(10)', 'VARCHAR(10)      NULL');
CALL wms_add_column('partners', 'country', '`country` VARCHAR(60)  NOT NULL DEFAULT ''Slovensko'' AFTER `zip`');
CALL wms_set_column('partners', 'country', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''Slovensko''');
CALL wms_add_column('partners', 'email', '`email` VARCHAR(120)     NULL AFTER `country`');
CALL wms_set_column('partners', 'email', 'VARCHAR(120)', 'VARCHAR(120)     NULL');
CALL wms_add_column('partners', 'phone', '`phone` VARCHAR(40)      NULL AFTER `email`');
CALL wms_set_column('partners', 'phone', 'VARCHAR(40)', 'VARCHAR(40)      NULL');
CALL wms_add_column('partners', 'contact_person', '`contact_person` VARCHAR(120)     NULL AFTER `phone`');
CALL wms_set_column('partners', 'contact_person', 'VARCHAR(120)', 'VARCHAR(120)     NULL');
CALL wms_add_column('partners', 'note', '`note` TEXT             NULL AFTER `contact_person`');
CALL wms_add_column('partners', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `note`');
CALL wms_add_column('partners', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_index('partners', 'uq_partner_code', 'UNIQUE KEY `uq_partner_code` (`company_id`,`code`)');
CALL wms_add_index('partners', 'idx_partner_name', 'KEY `idx_partner_name` (`company_id`,`name`)');
CALL wms_add_index('partners', 'idx_partner_plev', 'KEY `idx_partner_plev` (`price_level_id`)');
CALL wms_add_fk('partners', 'fk_partner_plev', 'FOREIGN KEY (`price_level_id`) REFERENCES `price_levels`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('partners', 'fk_partner_cur', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('partners', 'fk_partner_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- units
CALL wms_add_column('units', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('units', 'code', '`code` VARCHAR(10) NOT NULL AFTER `id`');
CALL wms_set_column('units', 'code', 'VARCHAR(10)', 'VARCHAR(10) NOT NULL');
CALL wms_add_column('units', 'name', '`name` VARCHAR(60) NOT NULL AFTER `code`');
CALL wms_set_column('units', 'name', 'VARCHAR(60)', 'VARCHAR(60) NOT NULL');
CALL wms_add_column('units', 'decimals', '`decimals` TINYINT     NOT NULL DEFAULT 3 AFTER `name`');
CALL wms_add_column('units', 'is_active', '`is_active` TINYINT(1)  NOT NULL DEFAULT 1 AFTER `decimals`');
CALL wms_add_index('units', 'uq_units_code', 'UNIQUE KEY `uq_units_code` (`code`)');

-- product_categories
CALL wms_add_column('product_categories', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('product_categories', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('product_categories', 'parent_id', '`parent_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `company_id`');
CALL wms_add_column('product_categories', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `parent_id`');
CALL wms_set_column('product_categories', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('product_categories', 'name', '`name` VARCHAR(120) NOT NULL AFTER `code`');
CALL wms_set_column('product_categories', 'name', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('product_categories', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `name`');
CALL wms_add_column('product_categories', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_index('product_categories', 'uq_cat_code', 'UNIQUE KEY `uq_cat_code` (`company_id`,`code`)');
CALL wms_add_index('product_categories', 'idx_cat_parent', 'KEY `idx_cat_parent` (`parent_id`)');
CALL wms_add_fk('product_categories', 'fk_cat_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('product_categories', 'fk_cat_parent', 'FOREIGN KEY (`parent_id`)  REFERENCES `product_categories`(`id`) ON DELETE SET NULL');

-- products
CALL wms_add_column('products', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('products', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('products', 'code', '`code` VARCHAR(40)  NOT NULL AFTER `company_id`');
CALL wms_set_column('products', 'code', 'VARCHAR(40)', 'VARCHAR(40)  NOT NULL');
CALL wms_add_column('products', 'ean', '`ean` VARCHAR(20)      NULL AFTER `code`');
CALL wms_set_column('products', 'ean', 'VARCHAR(20)', 'VARCHAR(20)      NULL');
CALL wms_add_column('products', 'name', '`name` VARCHAR(200) NOT NULL AFTER `ean`');
CALL wms_set_column('products', 'name', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL');
CALL wms_add_column('products', 'description', '`description` TEXT             NULL AFTER `name`');
CALL wms_add_column('products', 'category_id', '`category_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `description`');
CALL wms_add_column('products', 'unit_id', '`unit_id` INT UNSIGNED NOT NULL AFTER `category_id`');
CALL wms_add_column('products', 'vat_rate', '`vat_rate` DECIMAL(5,2)  NOT NULL DEFAULT 23.00 AFTER `unit_id`');
CALL wms_add_column('products', 'purchase_price', '`purchase_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `vat_rate`');
CALL wms_add_column('products', 'sale_price', '`sale_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `purchase_price`');
CALL wms_add_column('products', 'min_stock', '`min_stock` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `sale_price`');
CALL wms_add_column('products', 'max_stock', '`max_stock` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `min_stock`');
CALL wms_add_column('products', 'default_supplier_id', '`default_supplier_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `max_stock`');
CALL wms_add_column('products', 'pack_size', '`pack_size` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `default_supplier_id`');
CALL wms_add_column('products', 'weight_kg', '`weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `pack_size`');
CALL wms_add_column('products', 'volume_m3', '`volume_m3` DECIMAL(12,4) NOT NULL DEFAULT 0 AFTER `weight_kg`');
CALL wms_add_column('products', 'batch_tracked', '`batch_tracked` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `volume_m3`');
CALL wms_add_column('products', 'serial_tracked', '`serial_tracked` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `batch_tracked`');
CALL wms_add_column('products', 'allow_negative', '`allow_negative` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `serial_tracked`');
CALL wms_add_column('products', 'default_location_id', '`default_location_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `allow_negative`');
CALL wms_add_column('products', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `default_location_id`');
CALL wms_add_column('products', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_column('products', 'updated_at', '`updated_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_index('products', 'uq_prod_code', 'UNIQUE KEY `uq_prod_code` (`company_id`,`code`)');
CALL wms_add_index('products', 'idx_prod_name', 'KEY `idx_prod_name` (`company_id`,`name`)');
CALL wms_add_index('products', 'idx_prod_ean', 'KEY `idx_prod_ean` (`company_id`,`ean`)');
CALL wms_add_index('products', 'idx_prod_cat', 'KEY `idx_prod_cat` (`category_id`)');
CALL wms_add_index('products', 'idx_prod_unit', 'KEY `idx_prod_unit` (`unit_id`)');
CALL wms_add_index('products', 'idx_prod_active', 'KEY `idx_prod_active` (`company_id`,`is_active`)');
CALL wms_add_index('products', 'idx_prod_supplier', 'KEY `idx_prod_supplier` (`default_supplier_id`)');
CALL wms_add_index('products', 'idx_prod_defloc', 'KEY `idx_prod_defloc` (`default_location_id`)');
CALL wms_add_fk('products', 'fk_prod_supplier', 'FOREIGN KEY (`default_supplier_id`) REFERENCES `partners`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('products', 'fk_prod_company', 'FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('products', 'fk_prod_cat', 'FOREIGN KEY (`category_id`) REFERENCES `product_categories`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('products', 'fk_prod_unit', 'FOREIGN KEY (`unit_id`)     REFERENCES `units`(`id`) ON DELETE RESTRICT');

-- document_series
CALL wms_add_column('document_series', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('document_series', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('document_series', 'doc_type', '`doc_type` ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'') NOT NULL AFTER `company_id`');
CALL wms_set_column('document_series', 'doc_type', 'ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'')', 'ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'') NOT NULL');
CALL wms_add_column('document_series', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `doc_type`');
CALL wms_set_column('document_series', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('document_series', 'name', '`name` VARCHAR(100) NOT NULL AFTER `code`');
CALL wms_set_column('document_series', 'name', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL');
CALL wms_add_column('document_series', 'prefix', '`prefix` VARCHAR(10)  NOT NULL DEFAULT '''' AFTER `name`');
CALL wms_set_column('document_series', 'prefix', 'VARCHAR(10)', 'VARCHAR(10)  NOT NULL DEFAULT ''''');
CALL wms_add_column('document_series', 'year_part', '`year_part` SMALLINT     NOT NULL AFTER `prefix`');
CALL wms_add_column('document_series', 'number_length', '`number_length` TINYINT      NOT NULL DEFAULT 5 AFTER `year_part`');
CALL wms_add_column('document_series', 'next_number', '`next_number` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `number_length`');
CALL wms_add_column('document_series', 'is_default', '`is_default` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `next_number`');
CALL wms_add_column('document_series', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `is_default`');
CALL wms_add_column('document_series', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_index('document_series', 'uq_series_code', 'UNIQUE KEY `uq_series_code` (`company_id`,`code`,`year_part`)');
CALL wms_add_index('document_series', 'idx_series_type', 'KEY `idx_series_type` (`company_id`,`doc_type`)');
CALL wms_add_fk('document_series', 'fk_series_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- documents
CALL wms_add_column('documents', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('documents', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('documents', 'doc_type', '`doc_type` ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'') NOT NULL AFTER `company_id`');
CALL wms_set_column('documents', 'doc_type', 'ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'')', 'ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'') NOT NULL');
CALL wms_add_column('documents', 'series_id', '`series_id` INT UNSIGNED NOT NULL AFTER `doc_type`');
CALL wms_add_column('documents', 'number', '`number` VARCHAR(30)  NOT NULL AFTER `series_id`');
CALL wms_set_column('documents', 'number', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('documents', 'doc_date', '`doc_date` DATE         NOT NULL AFTER `number`');
CALL wms_add_column('documents', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `doc_date`');
CALL wms_add_column('documents', 'target_warehouse_id', '`target_warehouse_id` INT UNSIGNED    NULL DEFAULT NULL AFTER `warehouse_id`');
CALL wms_add_column('documents', 'partner_id', '`partner_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `target_warehouse_id`');
CALL wms_add_column('documents', 'currency_id', '`currency_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `partner_id`');
CALL wms_add_column('documents', 'exchange_rate', '`exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `currency_id`');
CALL wms_add_column('documents', 'status', '`status` ENUM(''DRAFT'',''CONFIRMED'',''POSTED'',''CANCELLED'') NOT NULL DEFAULT ''DRAFT'' AFTER `exchange_rate`');
CALL wms_set_column('documents', 'status', 'ENUM(''DRAFT'',''CONFIRMED'',''POSTED'',''CANCELLED'')', 'ENUM(''DRAFT'',''CONFIRMED'',''POSTED'',''CANCELLED'') NOT NULL DEFAULT ''DRAFT''');
CALL wms_add_column('documents', 'external_number', '`external_number` VARCHAR(50)      NULL AFTER `status`');
CALL wms_set_column('documents', 'external_number', 'VARCHAR(50)', 'VARCHAR(50)      NULL');
CALL wms_add_column('documents', 'reference', '`reference` VARCHAR(100)     NULL AFTER `external_number`');
CALL wms_set_column('documents', 'reference', 'VARCHAR(100)', 'VARCHAR(100)     NULL');
CALL wms_add_column('documents', 'note', '`note` TEXT             NULL AFTER `reference`');
CALL wms_add_column('documents', 'total_quantity', '`total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `note`');
CALL wms_add_column('documents', 'total_value', '`total_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `total_quantity`');
CALL wms_add_column('documents', 'item_count', '`item_count` INT          NOT NULL DEFAULT 0 AFTER `total_value`');
CALL wms_add_column('documents', 'source_document_id', '`source_document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `item_count`');
CALL wms_add_column('documents', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `source_document_id`');
CALL wms_add_column('documents', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('documents', 'updated_by', '`updated_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('documents', 'updated_at', '`updated_at` DATETIME         NULL DEFAULT NULL AFTER `updated_by`');
CALL wms_add_column('documents', 'posted_by', '`posted_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `updated_at`');
CALL wms_add_column('documents', 'posted_at', '`posted_at` DATETIME         NULL DEFAULT NULL AFTER `posted_by`');
CALL wms_add_column('documents', 'cancelled_by', '`cancelled_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `posted_at`');
CALL wms_add_column('documents', 'cancelled_at', '`cancelled_at` DATETIME         NULL DEFAULT NULL AFTER `cancelled_by`');
CALL wms_add_column('documents', 'order_id', '`order_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `cancelled_at`');
CALL wms_add_column('documents', 'sales_order_id', '`sales_order_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `order_id`');
CALL wms_add_column('documents', 'wave_id', '`wave_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `sales_order_id`');
CALL wms_add_column('documents', 'claim_id', '`claim_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `wave_id`');
CALL wms_add_column('documents', 'locked_by', '`locked_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `claim_id`');
CALL wms_add_column('documents', 'locked_at', '`locked_at` DATETIME         NULL DEFAULT NULL AFTER `locked_by`');
CALL wms_add_column('documents', 'is_reserved', '`is_reserved` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `locked_at`');
CALL wms_add_index('documents', 'uq_doc_number', 'UNIQUE KEY `uq_doc_number` (`company_id`,`number`)');
CALL wms_add_index('documents', 'idx_doc_list', 'KEY `idx_doc_list` (`company_id`,`doc_type`,`status`,`doc_date`)');
CALL wms_add_index('documents', 'idx_doc_wh', 'KEY `idx_doc_wh` (`warehouse_id`)');
CALL wms_add_index('documents', 'idx_doc_target', 'KEY `idx_doc_target` (`target_warehouse_id`)');
CALL wms_add_index('documents', 'idx_doc_partner', 'KEY `idx_doc_partner` (`partner_id`)');
CALL wms_add_index('documents', 'idx_doc_series', 'KEY `idx_doc_series` (`series_id`)');
CALL wms_add_index('documents', 'idx_doc_source', 'KEY `idx_doc_source` (`source_document_id`)');
CALL wms_add_index('documents', 'idx_doc_cb', 'KEY `idx_doc_cb` (`created_by`)');
CALL wms_add_index('documents', 'idx_doc_so', 'KEY `idx_doc_so` (`sales_order_id`)');
CALL wms_add_index('documents', 'idx_doc_order', 'KEY `idx_doc_order` (`order_id`)');
CALL wms_add_index('documents', 'idx_doc_wave', 'KEY `idx_doc_wave` (`wave_id`)');
CALL wms_add_fk('documents', 'fk_doc_so', 'FOREIGN KEY (`sales_order_id`) REFERENCES `orders`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('documents', 'fk_doc_order', 'FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('documents', 'fk_doc_cur', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('documents', 'fk_doc_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('documents', 'fk_doc_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('documents', 'fk_doc_twh', 'FOREIGN KEY (`target_warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('documents', 'fk_doc_partner', 'FOREIGN KEY (`partner_id`)   REFERENCES `partners`(`id`)   ON DELETE SET NULL');
CALL wms_add_fk('documents', 'fk_doc_series', 'FOREIGN KEY (`series_id`)    REFERENCES `document_series`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('documents', 'fk_doc_user', 'FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT');

-- document_items
CALL wms_add_column('document_items', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('document_items', 'document_id', '`document_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('document_items', 'line_no', '`line_no` INT          NOT NULL DEFAULT 1 AFTER `document_id`');
CALL wms_add_column('document_items', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `line_no`');
CALL wms_add_column('document_items', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('document_items', 'target_location_id', '`target_location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `location_id`');
CALL wms_add_column('document_items', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `target_location_id`');
CALL wms_set_column('document_items', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('document_items', 'expiry_date', '`expiry_date` DATE             NULL DEFAULT NULL AFTER `batch_no`');
CALL wms_add_column('document_items', 'serial_no', '`serial_no` VARCHAR(60)  NOT NULL DEFAULT '''' AFTER `expiry_date`');
CALL wms_set_column('document_items', 'serial_no', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''''');
CALL wms_add_column('document_items', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `serial_no`');
CALL wms_add_column('document_items', 'unit_id', '`unit_id` INT UNSIGNED NOT NULL AFTER `quantity`');
CALL wms_add_column('document_items', 'unit_factor', '`unit_factor` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `unit_id`');
CALL wms_add_column('document_items', 'unit_price', '`unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `unit_factor`');
CALL wms_add_column('document_items', 'discount_pct', '`discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_column('document_items', 'landed_cost', '`landed_cost` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `discount_pct`');
CALL wms_add_column('document_items', 'vat_rate', '`vat_rate` DECIMAL(5,2)  NOT NULL DEFAULT 23.00 AFTER `landed_cost`');
CALL wms_add_column('document_items', 'line_total', '`line_total` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `vat_rate`');
CALL wms_add_column('document_items', 'note', '`note` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `line_total`');
CALL wms_set_column('document_items', 'note', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('document_items', 'picked_quantity', '`picked_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `note`');
CALL wms_add_column('document_items', 'reserved_quantity', '`reserved_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `picked_quantity`');
CALL wms_add_column('document_items', 'picked_by', '`picked_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `reserved_quantity`');
CALL wms_add_column('document_items', 'picked_at', '`picked_at` DATETIME         NULL DEFAULT NULL AFTER `picked_by`');
CALL wms_add_column('document_items', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `picked_at`');
CALL wms_add_index('document_items', 'idx_di_doc', 'KEY `idx_di_doc` (`document_id`,`line_no`)');
CALL wms_add_index('document_items', 'idx_di_prod', 'KEY `idx_di_prod` (`product_id`)');
CALL wms_add_index('document_items', 'idx_di_unit', 'KEY `idx_di_unit` (`unit_id`)');
CALL wms_add_fk('document_items', 'fk_di_doc', 'FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('document_items', 'fk_di_prod', 'FOREIGN KEY (`product_id`)  REFERENCES `products`(`id`)  ON DELETE RESTRICT');
CALL wms_add_fk('document_items', 'fk_di_unit', 'FOREIGN KEY (`unit_id`)     REFERENCES `units`(`id`)     ON DELETE RESTRICT');

-- stock_items
CALL wms_add_column('stock_items', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('stock_items', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('stock_items', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('stock_items', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `warehouse_id`');
CALL wms_add_column('stock_items', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('stock_items', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `location_id`');
CALL wms_set_column('stock_items', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('stock_items', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `batch_no`');
CALL wms_add_column('stock_items', 'reserved_quantity', '`reserved_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `quantity`');
CALL wms_add_column('stock_items', 'blocked_quantity', '`blocked_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `reserved_quantity`');
CALL wms_add_column('stock_items', 'avg_price', '`avg_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `blocked_quantity`');
CALL wms_add_column('stock_items', 'expiry_date', '`expiry_date` DATE             NULL DEFAULT NULL AFTER `avg_price`');
CALL wms_add_column('stock_items', 'last_movement_at', '`last_movement_at` DATETIME         NULL DEFAULT NULL AFTER `expiry_date`');
CALL wms_add_column('stock_items', 'updated_at', '`updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `last_movement_at`');
CALL wms_add_index('stock_items', 'uq_stock', 'UNIQUE KEY `uq_stock` (`company_id`,`warehouse_id`,`product_id`,`location_id`,`batch_no`)');
CALL wms_add_index('stock_items', 'idx_stock_prod', 'KEY `idx_stock_prod` (`product_id`)');
CALL wms_add_index('stock_items', 'idx_stock_wh', 'KEY `idx_stock_wh` (`warehouse_id`)');
CALL wms_add_fk('stock_items', 'fk_st_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('stock_items', 'fk_st_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('stock_items', 'fk_st_prod', 'FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE RESTRICT');

-- stock_movements
CALL wms_add_column('stock_movements', 'id', '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('stock_movements', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('stock_movements', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('stock_movements', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `warehouse_id`');
CALL wms_add_column('stock_movements', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('stock_movements', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `location_id`');
CALL wms_set_column('stock_movements', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('stock_movements', 'document_id', '`document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `batch_no`');
CALL wms_add_column('stock_movements', 'document_item_id', '`document_item_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `document_id`');
CALL wms_add_column('stock_movements', 'doc_type', '`doc_type` ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'',''PL'') NOT NULL AFTER `document_item_id`');
CALL wms_set_column('stock_movements', 'doc_type', 'ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'',''PL'')', 'ENUM(''PR'',''VY'',''PP'',''VO'',''VD'',''IP'',''IM'',''PL'') NOT NULL');
CALL wms_add_column('stock_movements', 'movement_type', '`movement_type` ENUM(''IN'',''OUT'') NOT NULL AFTER `doc_type`');
CALL wms_set_column('stock_movements', 'movement_type', 'ENUM(''IN'',''OUT'')', 'ENUM(''IN'',''OUT'') NOT NULL');
CALL wms_add_column('stock_movements', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL AFTER `movement_type`');
CALL wms_add_column('stock_movements', 'quantity_before', '`quantity_before` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `quantity`');
CALL wms_add_column('stock_movements', 'quantity_after', '`quantity_after` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `quantity_before`');
CALL wms_add_column('stock_movements', 'unit_price', '`unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `quantity_after`');
CALL wms_add_column('stock_movements', 'total_value', '`total_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_column('stock_movements', 'movement_date', '`movement_date` DATE         NOT NULL AFTER `total_value`');
CALL wms_add_column('stock_movements', 'note', '`note` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `movement_date`');
CALL wms_set_column('stock_movements', 'note', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('stock_movements', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `note`');
CALL wms_add_column('stock_movements', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('stock_movements', 'idx_mv_company', 'KEY `idx_mv_company` (`company_id`,`movement_date`)');
CALL wms_add_index('stock_movements', 'idx_mv_prod', 'KEY `idx_mv_prod` (`product_id`,`movement_date`)');
CALL wms_add_index('stock_movements', 'idx_mv_doc', 'KEY `idx_mv_doc` (`document_id`)');
CALL wms_add_index('stock_movements', 'idx_mv_wh', 'KEY `idx_mv_wh` (`warehouse_id`)');
CALL wms_add_index('stock_movements', 'idx_mv_user', 'KEY `idx_mv_user` (`created_by`)');
CALL wms_add_fk('stock_movements', 'fk_mv_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('stock_movements', 'fk_mv_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('stock_movements', 'fk_mv_prod', 'FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE RESTRICT');
CALL wms_add_fk('stock_movements', 'fk_mv_doc', 'FOREIGN KEY (`document_id`)  REFERENCES `documents`(`id`)  ON DELETE SET NULL');
CALL wms_add_fk('stock_movements', 'fk_mv_user', 'FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT');

-- password_resets
CALL wms_add_column('password_resets', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('password_resets', 'user_id', '`user_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('password_resets', 'token_hash', '`token_hash` CHAR(64)     NOT NULL AFTER `user_id`');
CALL wms_add_column('password_resets', 'ip_address', '`ip_address` VARCHAR(45)  NOT NULL DEFAULT '''' AFTER `token_hash`');
CALL wms_set_column('password_resets', 'ip_address', 'VARCHAR(45)', 'VARCHAR(45)  NOT NULL DEFAULT ''''');
CALL wms_add_column('password_resets', 'expires_at', '`expires_at` DATETIME     NOT NULL AFTER `ip_address`');
CALL wms_add_column('password_resets', 'used_at', '`used_at` DATETIME         NULL DEFAULT NULL AFTER `expires_at`');
CALL wms_add_column('password_resets', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `used_at`');
CALL wms_add_index('password_resets', 'uq_pr_token', 'UNIQUE KEY `uq_pr_token` (`token_hash`)');
CALL wms_add_index('password_resets', 'idx_pr_user', 'KEY `idx_pr_user` (`user_id`,`expires_at`)');
CALL wms_add_fk('password_resets', 'fk_pr_user', 'FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE');

-- login_attempts
CALL wms_add_column('login_attempts', 'id', '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('login_attempts', 'ip_address', '`ip_address` VARCHAR(45)  NOT NULL AFTER `id`');
CALL wms_set_column('login_attempts', 'ip_address', 'VARCHAR(45)', 'VARCHAR(45)  NOT NULL');
CALL wms_add_column('login_attempts', 'login', '`login` VARCHAR(60)  NOT NULL DEFAULT '''' AFTER `ip_address`');
CALL wms_set_column('login_attempts', 'login', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''''');
CALL wms_add_column('login_attempts', 'success', '`success` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `login`');
CALL wms_add_column('login_attempts', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `success`');
CALL wms_add_index('login_attempts', 'idx_la_ip', 'KEY `idx_la_ip` (`ip_address`,`created_at`)');
CALL wms_add_index('login_attempts', 'idx_la_created', 'KEY `idx_la_created` (`created_at`)');

-- user_sessions
CALL wms_add_column('user_sessions', 'id', '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('user_sessions', 'user_id', '`user_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('user_sessions', 'key_hash', '`key_hash` CHAR(64)     NOT NULL AFTER `user_id`');
CALL wms_add_column('user_sessions', 'kind', '`kind` VARCHAR(10)  NOT NULL DEFAULT ''PC'' AFTER `key_hash`');
CALL wms_set_column('user_sessions', 'kind', 'VARCHAR(10)', 'VARCHAR(10)  NOT NULL DEFAULT ''PC''');
CALL wms_add_column('user_sessions', 'ip_address', '`ip_address` VARCHAR(45)  NOT NULL DEFAULT '''' AFTER `kind`');
CALL wms_set_column('user_sessions', 'ip_address', 'VARCHAR(45)', 'VARCHAR(45)  NOT NULL DEFAULT ''''');
CALL wms_add_column('user_sessions', 'user_agent', '`user_agent` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `ip_address`');
CALL wms_set_column('user_sessions', 'user_agent', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('user_sessions', 'device_uid', '`device_uid` CHAR(32)     NOT NULL DEFAULT '''' AFTER `user_agent`');
CALL wms_add_column('user_sessions', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `device_uid`');
CALL wms_add_column('user_sessions', 'last_seen_at', '`last_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_at`');
CALL wms_add_column('user_sessions', 'seat_until', '`seat_until` DATETIME         NULL DEFAULT NULL AFTER `last_seen_at`');
CALL wms_add_column('user_sessions', 'revoked_at', '`revoked_at` DATETIME         NULL DEFAULT NULL AFTER `seat_until`');
CALL wms_add_index('user_sessions', 'uq_usess_key', 'UNIQUE KEY `uq_usess_key` (`key_hash`)');
CALL wms_add_index('user_sessions', 'idx_usess_user', 'KEY `idx_usess_user` (`user_id`,`revoked_at`,`last_seen_at`)');
CALL wms_add_index('user_sessions', 'idx_usess_seen', 'KEY `idx_usess_seen` (`last_seen_at`)');
CALL wms_add_index('user_sessions', 'idx_usess_seat', 'KEY `idx_usess_seat` (`kind`,`seat_until`)');
CALL wms_add_fk('user_sessions', 'fk_usess_user', 'FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE');

-- scanner_devices
CALL wms_add_column('scanner_devices', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('scanner_devices', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('scanner_devices', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('scanner_devices', 'device_uid', '`device_uid` CHAR(32)     NOT NULL AFTER `warehouse_id`');
CALL wms_add_column('scanner_devices', 'name', '`name` VARCHAR(60)  NOT NULL DEFAULT '''' AFTER `device_uid`');
CALL wms_set_column('scanner_devices', 'name', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''''');
CALL wms_add_column('scanner_devices', 'kind', '`kind` VARCHAR(10)  NOT NULL DEFAULT ''WEB'' AFTER `name`');
CALL wms_set_column('scanner_devices', 'kind', 'VARCHAR(10)', 'VARCHAR(10)  NOT NULL DEFAULT ''WEB''');
CALL wms_add_column('scanner_devices', 'model', '`model` VARCHAR(120) NOT NULL DEFAULT '''' AFTER `kind`');
CALL wms_set_column('scanner_devices', 'model', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL DEFAULT ''''');
CALL wms_add_column('scanner_devices', 'app_version', '`app_version` VARCHAR(20)  NOT NULL DEFAULT '''' AFTER `model`');
CALL wms_set_column('scanner_devices', 'app_version', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL DEFAULT ''''');
CALL wms_add_column('scanner_devices', 'last_user_id', '`last_user_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `app_version`');
CALL wms_add_column('scanner_devices', 'last_seen_at', '`last_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `last_user_id`');
CALL wms_add_column('scanner_devices', 'is_blocked', '`is_blocked` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `last_seen_at`');
CALL wms_add_column('scanner_devices', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_blocked`');
CALL wms_add_index('scanner_devices', 'uq_scd_dev_wh', 'UNIQUE KEY `uq_scd_dev_wh` (`device_uid`,`warehouse_id`)');
CALL wms_add_index('scanner_devices', 'idx_scd_wh', 'KEY `idx_scd_wh` (`warehouse_id`)');
CALL wms_add_index('scanner_devices', 'idx_scd_company', 'KEY `idx_scd_company` (`company_id`)');
CALL wms_add_fk('scanner_devices', 'fk_scd_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('scanner_devices', 'fk_scd_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('scanner_devices', 'fk_scd_user', 'FOREIGN KEY (`last_user_id`) REFERENCES `users`(`id`)      ON DELETE SET NULL');

-- user_warehouses
CALL wms_add_column('user_warehouses', 'user_id', '`user_id` INT UNSIGNED NOT NULL FIRST');
CALL wms_add_column('user_warehouses', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `user_id`');
CALL wms_add_column('user_warehouses', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_index('user_warehouses', 'idx_uw_company', 'KEY `idx_uw_company` (`company_id`)');
CALL wms_add_index('user_warehouses', 'idx_uw_wh', 'KEY `idx_uw_wh` (`warehouse_id`)');
CALL wms_add_fk('user_warehouses', 'fk_uw_user', 'FOREIGN KEY (`user_id`)      REFERENCES `users`(`id`)      ON DELETE CASCADE');
CALL wms_add_fk('user_warehouses', 'fk_uw_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('user_warehouses', 'fk_uw_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE');

-- product_barcodes
CALL wms_add_column('product_barcodes', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('product_barcodes', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('product_barcodes', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('product_barcodes', 'code', '`code` VARCHAR(60)  NOT NULL AFTER `product_id`');
CALL wms_set_column('product_barcodes', 'code', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL');
CALL wms_add_column('product_barcodes', 'pack_qty', '`pack_qty` DECIMAL(15,3) NOT NULL DEFAULT 1 AFTER `code`');
CALL wms_add_column('product_barcodes', 'note', '`note` VARCHAR(100) NOT NULL DEFAULT '''' AFTER `pack_qty`');
CALL wms_set_column('product_barcodes', 'note', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL DEFAULT ''''');
CALL wms_add_column('product_barcodes', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `note`');
CALL wms_add_index('product_barcodes', 'uq_pb_code', 'UNIQUE KEY `uq_pb_code` (`company_id`,`code`)');
CALL wms_add_index('product_barcodes', 'idx_pb_product', 'KEY `idx_pb_product` (`product_id`)');
CALL wms_add_fk('product_barcodes', 'fk_pb_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('product_barcodes', 'fk_pb_product', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE');

-- supplier_prices
CALL wms_add_column('supplier_prices', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('supplier_prices', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('supplier_prices', 'partner_id', '`partner_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('supplier_prices', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `partner_id`');
CALL wms_add_column('supplier_prices', 'unit_price', '`unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('supplier_prices', 'min_qty', '`min_qty` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_column('supplier_prices', 'valid_from', '`valid_from` DATE         NOT NULL AFTER `min_qty`');
CALL wms_add_column('supplier_prices', 'valid_to', '`valid_to` DATE             NULL DEFAULT NULL AFTER `valid_from`');
CALL wms_add_column('supplier_prices', 'supplier_code', '`supplier_code` VARCHAR(60) NOT NULL DEFAULT '''' AFTER `valid_to`');
CALL wms_set_column('supplier_prices', 'supplier_code', 'VARCHAR(60)', 'VARCHAR(60) NOT NULL DEFAULT ''''');
CALL wms_add_column('supplier_prices', 'note', '`note` VARCHAR(150) NOT NULL DEFAULT '''' AFTER `supplier_code`');
CALL wms_set_column('supplier_prices', 'note', 'VARCHAR(150)', 'VARCHAR(150) NOT NULL DEFAULT ''''');
CALL wms_add_column('supplier_prices', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `note`');
CALL wms_add_column('supplier_prices', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('supplier_prices', 'idx_sp_lookup', 'KEY `idx_sp_lookup` (`company_id`,`product_id`,`partner_id`,`valid_from`)');
CALL wms_add_index('supplier_prices', 'idx_sp_partner', 'KEY `idx_sp_partner` (`partner_id`)');
CALL wms_add_fk('supplier_prices', 'fk_sp_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('supplier_prices', 'fk_sp_partner', 'FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('supplier_prices', 'fk_sp_product', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('supplier_prices', 'fk_sp_user', 'FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)     ON DELETE RESTRICT');

-- orders
CALL wms_add_column('orders', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('orders', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('orders', 'order_type', '`order_type` ENUM(''PURCHASE'',''SALES'') NOT NULL DEFAULT ''PURCHASE'' AFTER `company_id`');
CALL wms_set_column('orders', 'order_type', 'ENUM(''PURCHASE'',''SALES'')', 'ENUM(''PURCHASE'',''SALES'') NOT NULL DEFAULT ''PURCHASE''');
CALL wms_add_column('orders', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `order_type`');
CALL wms_add_column('orders', 'partner_id', '`partner_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `warehouse_id`');
CALL wms_add_column('orders', 'currency_id', '`currency_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `partner_id`');
CALL wms_add_column('orders', 'exchange_rate', '`exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `currency_id`');
CALL wms_add_column('orders', 'number', '`number` VARCHAR(30)  NOT NULL AFTER `exchange_rate`');
CALL wms_set_column('orders', 'number', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('orders', 'status', '`status` ENUM(''DRAFT'',''SENT'',''CONFIRMED'',''PARTIAL'',''COMPLETED'',''CANCELLED'') NOT NULL DEFAULT ''DRAFT'' AFTER `number`');
CALL wms_set_column('orders', 'status', 'ENUM(''DRAFT'',''SENT'',''CONFIRMED'',''PARTIAL'',''COMPLETED'',''CANCELLED'')', 'ENUM(''DRAFT'',''SENT'',''CONFIRMED'',''PARTIAL'',''COMPLETED'',''CANCELLED'') NOT NULL DEFAULT ''DRAFT''');
CALL wms_add_column('orders', 'order_date', '`order_date` DATE         NOT NULL AFTER `status`');
CALL wms_add_column('orders', 'expected_date', '`expected_date` DATE             NULL DEFAULT NULL AFTER `order_date`');
CALL wms_add_column('orders', 'required_date', '`required_date` DATE             NULL DEFAULT NULL AFTER `expected_date`');
CALL wms_add_column('orders', 'confirmed_at', '`confirmed_at` DATETIME         NULL DEFAULT NULL AFTER `required_date`');
CALL wms_add_column('orders', 'reference', '`reference` VARCHAR(100) NOT NULL DEFAULT '''' AFTER `confirmed_at`');
CALL wms_set_column('orders', 'reference', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL DEFAULT ''''');
CALL wms_add_column('orders', 'delivery_address', '`delivery_address` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `reference`');
CALL wms_set_column('orders', 'delivery_address', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('orders', 'note', '`note` TEXT             NULL AFTER `delivery_address`');
CALL wms_add_column('orders', 'item_count', '`item_count` INT          NOT NULL DEFAULT 0 AFTER `note`');
CALL wms_add_column('orders', 'total_quantity', '`total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `item_count`');
CALL wms_add_column('orders', 'total_value', '`total_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `total_quantity`');
CALL wms_add_column('orders', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `total_value`');
CALL wms_add_column('orders', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('orders', 'sent_at', '`sent_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('orders', 'closed_at', '`closed_at` DATETIME         NULL DEFAULT NULL AFTER `sent_at`');
CALL wms_add_index('orders', 'uq_ord_number', 'UNIQUE KEY `uq_ord_number` (`company_id`,`number`)');
CALL wms_add_index('orders', 'idx_ord_status', 'KEY `idx_ord_status` (`company_id`,`status`)');
CALL wms_add_index('orders', 'idx_ord_partner', 'KEY `idx_ord_partner` (`partner_id`)');
CALL wms_add_index('orders', 'idx_ord_wh', 'KEY `idx_ord_wh` (`warehouse_id`)');
CALL wms_add_index('orders', 'idx_ord_type', 'KEY `idx_ord_type` (`company_id`,`order_type`,`status`)');
CALL wms_add_fk('orders', 'fk_ord_currency', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('orders', 'fk_ord_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('orders', 'fk_ord_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('orders', 'fk_ord_partner', 'FOREIGN KEY (`partner_id`)   REFERENCES `partners`(`id`)   ON DELETE SET NULL');
CALL wms_add_fk('orders', 'fk_ord_user', 'FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT');

-- order_items
CALL wms_add_column('order_items', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('order_items', 'order_id', '`order_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('order_items', 'line_no', '`line_no` INT          NOT NULL DEFAULT 1 AFTER `order_id`');
CALL wms_add_column('order_items', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `line_no`');
CALL wms_add_column('order_items', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('order_items', 'received_quantity', '`received_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `quantity`');
CALL wms_add_column('order_items', 'reserved_quantity', '`reserved_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `received_quantity`');
CALL wms_add_column('order_items', 'delivered_quantity', '`delivered_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `reserved_quantity`');
CALL wms_add_column('order_items', 'unit_id', '`unit_id` INT UNSIGNED NOT NULL AFTER `delivered_quantity`');
CALL wms_add_column('order_items', 'unit_factor', '`unit_factor` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `unit_id`');
CALL wms_add_column('order_items', 'unit_price', '`unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `unit_factor`');
CALL wms_add_column('order_items', 'discount_pct', '`discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_column('order_items', 'vat_rate', '`vat_rate` DECIMAL(5,2)  NOT NULL DEFAULT 23.00 AFTER `discount_pct`');
CALL wms_add_column('order_items', 'line_total', '`line_total` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `vat_rate`');
CALL wms_add_column('order_items', 'note', '`note` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `line_total`');
CALL wms_set_column('order_items', 'note', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_index('order_items', 'idx_oi_order', 'KEY `idx_oi_order` (`order_id`,`line_no`)');
CALL wms_add_index('order_items', 'idx_oi_product', 'KEY `idx_oi_product` (`product_id`)');
CALL wms_add_fk('order_items', 'fk_oi_order', 'FOREIGN KEY (`order_id`)   REFERENCES `orders`(`id`)   ON DELETE CASCADE');
CALL wms_add_fk('order_items', 'fk_oi_product', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('order_items', 'fk_oi_unit', 'FOREIGN KEY (`unit_id`)    REFERENCES `units`(`id`)    ON DELETE RESTRICT');

-- inventories
CALL wms_add_column('inventories', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('inventories', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('inventories', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('inventories', 'number', '`number` VARCHAR(30)  NOT NULL AFTER `warehouse_id`');
CALL wms_set_column('inventories', 'number', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('inventories', 'name', '`name` VARCHAR(120) NOT NULL AFTER `number`');
CALL wms_set_column('inventories', 'name', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('inventories', 'status', '`status` ENUM(''OPEN'',''COUNTING'',''CLOSED'',''CANCELLED'') NOT NULL DEFAULT ''OPEN'' AFTER `name`');
CALL wms_set_column('inventories', 'status', 'ENUM(''OPEN'',''COUNTING'',''CLOSED'',''CANCELLED'')', 'ENUM(''OPEN'',''COUNTING'',''CLOSED'',''CANCELLED'') NOT NULL DEFAULT ''OPEN''');
CALL wms_add_column('inventories', 'is_blind', '`is_blind` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `status`');
CALL wms_add_column('inventories', 'scope', '`scope` ENUM(''FULL'',''ZONE'',''RACK'',''CATEGORY'',''ABC'') NOT NULL DEFAULT ''FULL'' AFTER `is_blind`');
CALL wms_set_column('inventories', 'scope', 'ENUM(''FULL'',''ZONE'',''RACK'',''CATEGORY'',''ABC'')', 'ENUM(''FULL'',''ZONE'',''RACK'',''CATEGORY'',''ABC'') NOT NULL DEFAULT ''FULL''');
CALL wms_add_column('inventories', 'scope_value', '`scope_value` VARCHAR(60) NOT NULL DEFAULT '''' AFTER `scope`');
CALL wms_set_column('inventories', 'scope_value', 'VARCHAR(60)', 'VARCHAR(60) NOT NULL DEFAULT ''''');
CALL wms_add_column('inventories', 'cycle_days', '`cycle_days` INT NOT NULL DEFAULT 0 AFTER `scope_value`');
CALL wms_add_column('inventories', 'recount_other', '`recount_other` TINYINT(1) NOT NULL DEFAULT 1 AFTER `cycle_days`');
CALL wms_add_column('inventories', 'inventory_date', '`inventory_date` DATE         NOT NULL AFTER `recount_other`');
CALL wms_add_column('inventories', 'note', '`note` TEXT             NULL AFTER `inventory_date`');
CALL wms_add_column('inventories', 'document_id', '`document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `note`');
CALL wms_add_column('inventories', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `document_id`');
CALL wms_add_column('inventories', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('inventories', 'closed_by', '`closed_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('inventories', 'closed_at', '`closed_at` DATETIME         NULL DEFAULT NULL AFTER `closed_by`');
CALL wms_add_index('inventories', 'uq_inv_number', 'UNIQUE KEY `uq_inv_number` (`company_id`,`number`)');
CALL wms_add_index('inventories', 'idx_inv_wh', 'KEY `idx_inv_wh` (`warehouse_id`)');
CALL wms_add_index('inventories', 'idx_inv_user', 'KEY `idx_inv_user` (`created_by`)');
CALL wms_add_index('inventories', 'idx_inv_doc', 'KEY `idx_inv_doc` (`document_id`)');
CALL wms_add_fk('inventories', 'fk_inv_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('inventories', 'fk_inv_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('inventories', 'fk_inv_user', 'FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`)      ON DELETE RESTRICT');

-- inventory_items
CALL wms_add_column('inventory_items', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('inventory_items', 'inventory_id', '`inventory_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('inventory_items', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `inventory_id`');
CALL wms_add_column('inventory_items', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('inventory_items', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `location_id`');
CALL wms_set_column('inventory_items', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('inventory_items', 'system_quantity', '`system_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `batch_no`');
CALL wms_add_column('inventory_items', 'counted_quantity', '`counted_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `system_quantity`');
CALL wms_add_column('inventory_items', 'difference_quantity', '`difference_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `counted_quantity`');
CALL wms_add_column('inventory_items', 'unit_price', '`unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `difference_quantity`');
CALL wms_add_column('inventory_items', 'difference_value', '`difference_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_column('inventory_items', 'is_counted', '`is_counted` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `difference_value`');
CALL wms_add_column('inventory_items', 'counted_by', '`counted_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `is_counted`');
CALL wms_add_column('inventory_items', 'counted_at', '`counted_at` DATETIME         NULL DEFAULT NULL AFTER `counted_by`');
CALL wms_add_column('inventory_items', 'note', '`note` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `counted_at`');
CALL wms_set_column('inventory_items', 'note', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('inventory_items', 'recount', '`recount` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `note`');
CALL wms_add_column('inventory_items', 'first_quantity', '`first_quantity` DECIMAL(15,3)    NULL DEFAULT NULL AFTER `recount`');
CALL wms_add_column('inventory_items', 'first_by', '`first_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `first_quantity`');
CALL wms_add_index('inventory_items', 'uq_invitem', 'UNIQUE KEY `uq_invitem` (`inventory_id`,`product_id`,`location_id`,`batch_no`)');
CALL wms_add_index('inventory_items', 'idx_ii_prod', 'KEY `idx_ii_prod` (`product_id`)');
CALL wms_add_fk('inventory_items', 'fk_ii_inv', 'FOREIGN KEY (`inventory_id`) REFERENCES `inventories`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('inventory_items', 'fk_ii_prod', 'FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)    ON DELETE RESTRICT');

-- usage_counters
CALL wms_add_column('usage_counters', 'ckey', '`ckey` VARCHAR(40)     NOT NULL FIRST');
CALL wms_set_column('usage_counters', 'ckey', 'VARCHAR(40)', 'VARCHAR(40)     NOT NULL');
CALL wms_add_column('usage_counters', 'n', '`n` BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `ckey`');

-- scan_tokens
CALL wms_add_column('scan_tokens', 'token', '`token` CHAR(16)     NOT NULL FIRST');
CALL wms_add_column('scan_tokens', 'user_id', '`user_id` INT UNSIGNED NOT NULL AFTER `token`');
CALL wms_add_column('scan_tokens', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `user_id`');
CALL wms_add_index('scan_tokens', 'idx_st_created', 'KEY `idx_st_created` (`created_at`)');

-- audit_log
CALL wms_add_column('audit_log', 'id', '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('audit_log', 'company_id', '`company_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `id`');
CALL wms_add_column('audit_log', 'user_id', '`user_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `company_id`');
CALL wms_add_column('audit_log', 'username', '`username` VARCHAR(60)  NOT NULL DEFAULT '''' AFTER `user_id`');
CALL wms_set_column('audit_log', 'username', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''''');
CALL wms_add_column('audit_log', 'entity_type', '`entity_type` VARCHAR(40)  NOT NULL AFTER `username`');
CALL wms_set_column('audit_log', 'entity_type', 'VARCHAR(40)', 'VARCHAR(40)  NOT NULL');
CALL wms_add_column('audit_log', 'entity_id', '`entity_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `entity_type`');
CALL wms_add_column('audit_log', 'action', '`action` VARCHAR(30)  NOT NULL AFTER `entity_id`');
CALL wms_set_column('audit_log', 'action', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('audit_log', 'description', '`description` VARCHAR(500) NOT NULL DEFAULT '''' AFTER `action`');
CALL wms_set_column('audit_log', 'description', 'VARCHAR(500)', 'VARCHAR(500) NOT NULL DEFAULT ''''');
CALL wms_add_column('audit_log', 'ip_address', '`ip_address` VARCHAR(45)  NOT NULL DEFAULT '''' AFTER `description`');
CALL wms_set_column('audit_log', 'ip_address', 'VARCHAR(45)', 'VARCHAR(45)  NOT NULL DEFAULT ''''');
CALL wms_add_column('audit_log', 'user_agent', '`user_agent` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `ip_address`');
CALL wms_set_column('audit_log', 'user_agent', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('audit_log', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `user_agent`');
CALL wms_add_index('audit_log', 'idx_audit_company', 'KEY `idx_audit_company` (`company_id`,`created_at`)');
CALL wms_add_index('audit_log', 'idx_audit_entity', 'KEY `idx_audit_entity` (`entity_type`,`entity_id`)');
CALL wms_add_index('audit_log', 'idx_audit_user', 'KEY `idx_audit_user` (`user_id`)');

-- currencies
CALL wms_add_column('currencies', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('currencies', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('currencies', 'code', '`code` VARCHAR(3)   NOT NULL AFTER `company_id`');
CALL wms_set_column('currencies', 'code', 'VARCHAR(3)', 'VARCHAR(3)   NOT NULL');
CALL wms_add_column('currencies', 'name', '`name` VARCHAR(60)  NOT NULL AFTER `code`');
CALL wms_set_column('currencies', 'name', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL');
CALL wms_add_column('currencies', 'symbol', '`symbol` VARCHAR(6)   NOT NULL DEFAULT '''' AFTER `name`');
CALL wms_set_column('currencies', 'symbol', 'VARCHAR(6)', 'VARCHAR(6)   NOT NULL DEFAULT ''''');
CALL wms_add_column('currencies', 'decimals', '`decimals` TINYINT      NOT NULL DEFAULT 2 AFTER `symbol`');
CALL wms_add_column('currencies', 'unit', '`unit` DECIMAL(12,4) NOT NULL DEFAULT 1 AFTER `decimals`');
CALL wms_add_column('currencies', 'is_home', '`is_home` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `unit`');
CALL wms_add_column('currencies', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `is_home`');
CALL wms_add_column('currencies', 'sort_order', '`sort_order` INT          NOT NULL DEFAULT 0 AFTER `is_active`');
CALL wms_add_column('currencies', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `sort_order`');
CALL wms_add_index('currencies', 'uq_cur_code', 'UNIQUE KEY `uq_cur_code` (`company_id`,`code`)');
CALL wms_add_index('currencies', 'idx_cur_home', 'KEY `idx_cur_home` (`company_id`,`is_home`)');
CALL wms_add_fk('currencies', 'fk_cur_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- exchange_rates
CALL wms_add_column('exchange_rates', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('exchange_rates', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('exchange_rates', 'currency_id', '`currency_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('exchange_rates', 'valid_from', '`valid_from` DATE         NOT NULL AFTER `currency_id`');
CALL wms_add_column('exchange_rates', 'rate', '`rate` DECIMAL(18,6) NOT NULL AFTER `valid_from`');
CALL wms_add_column('exchange_rates', 'note', '`note` VARCHAR(100) NOT NULL DEFAULT '''' AFTER `rate`');
CALL wms_set_column('exchange_rates', 'note', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL DEFAULT ''''');
CALL wms_add_column('exchange_rates', 'created_by', '`created_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `note`');
CALL wms_add_column('exchange_rates', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('exchange_rates', 'uq_rate', 'UNIQUE KEY `uq_rate` (`currency_id`,`valid_from`)');
CALL wms_add_index('exchange_rates', 'idx_rate_look', 'KEY `idx_rate_look` (`company_id`,`currency_id`,`valid_from`)');
CALL wms_add_fk('exchange_rates', 'fk_rate_company', 'FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('exchange_rates', 'fk_rate_currency', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE CASCADE');

-- unit_conversions
CALL wms_add_column('unit_conversions', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('unit_conversions', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('unit_conversions', 'product_id', '`product_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `company_id`');
CALL wms_add_column('unit_conversions', 'unit_id', '`unit_id` INT UNSIGNED NOT NULL AFTER `product_id`');
CALL wms_add_column('unit_conversions', 'base_unit_id', '`base_unit_id` INT UNSIGNED   NULL DEFAULT NULL AFTER `unit_id`');
CALL wms_add_column('unit_conversions', 'factor', '`factor` DECIMAL(18,6) NOT NULL AFTER `base_unit_id`');
CALL wms_add_column('unit_conversions', 'ean', '`ean` VARCHAR(20)      NULL DEFAULT NULL AFTER `factor`');
CALL wms_set_column('unit_conversions', 'ean', 'VARCHAR(20)', 'VARCHAR(20)      NULL DEFAULT NULL');
CALL wms_add_column('unit_conversions', 'weight_kg', '`weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `ean`');
CALL wms_add_column('unit_conversions', 'volume_m3', '`volume_m3` DECIMAL(12,4) NOT NULL DEFAULT 0 AFTER `weight_kg`');
CALL wms_add_column('unit_conversions', 'use_purchase', '`use_purchase` TINYINT(1) NOT NULL DEFAULT 0 AFTER `volume_m3`');
CALL wms_add_column('unit_conversions', 'use_sale', '`use_sale` TINYINT(1) NOT NULL DEFAULT 0 AFTER `use_purchase`');
CALL wms_add_column('unit_conversions', 'use_stock', '`use_stock` TINYINT(1) NOT NULL DEFAULT 0 AFTER `use_sale`');
CALL wms_add_column('unit_conversions', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `use_stock`');
CALL wms_add_column('unit_conversions', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`');
CALL wms_add_index('unit_conversions', 'uq_conv', 'UNIQUE KEY `uq_conv` (`company_id`,`product_id`,`unit_id`)');
CALL wms_add_index('unit_conversions', 'idx_conv_prod', 'KEY `idx_conv_prod` (`product_id`)');
CALL wms_add_index('unit_conversions', 'idx_conv_ean', 'KEY `idx_conv_ean` (`company_id`,`ean`)');
CALL wms_add_fk('unit_conversions', 'fk_conv_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('unit_conversions', 'fk_conv_prod', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('unit_conversions', 'fk_conv_unit', 'FOREIGN KEY (`unit_id`)    REFERENCES `units`(`id`)     ON DELETE CASCADE');
CALL wms_add_fk('unit_conversions', 'fk_conv_base', 'FOREIGN KEY (`base_unit_id`) REFERENCES `units`(`id`)   ON DELETE SET NULL');

-- price_levels
CALL wms_add_column('price_levels', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('price_levels', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('price_levels', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('price_levels', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('price_levels', 'name', '`name` VARCHAR(80)  NOT NULL AFTER `code`');
CALL wms_set_column('price_levels', 'name', 'VARCHAR(80)', 'VARCHAR(80)  NOT NULL');
CALL wms_add_column('price_levels', 'kind', '`kind` ENUM(''FIXED'',''MARGIN'',''DISCOUNT'') NOT NULL DEFAULT ''FIXED'' AFTER `name`');
CALL wms_set_column('price_levels', 'kind', 'ENUM(''FIXED'',''MARGIN'',''DISCOUNT'')', 'ENUM(''FIXED'',''MARGIN'',''DISCOUNT'') NOT NULL DEFAULT ''FIXED''');
CALL wms_add_column('price_levels', 'value', '`value` DECIMAL(9,4) NOT NULL DEFAULT 0 AFTER `kind`');
CALL wms_add_column('price_levels', 'currency_id', '`currency_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `value`');
CALL wms_add_column('price_levels', 'with_vat', '`with_vat` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `currency_id`');
CALL wms_add_column('price_levels', 'rounding', '`rounding` DECIMAL(9,4) NOT NULL DEFAULT 0 AFTER `with_vat`');
CALL wms_add_column('price_levels', 'is_default', '`is_default` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `rounding`');
CALL wms_add_column('price_levels', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `is_default`');
CALL wms_add_column('price_levels', 'sort_order', '`sort_order` INT          NOT NULL DEFAULT 0 AFTER `is_active`');
CALL wms_add_column('price_levels', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `sort_order`');
CALL wms_add_index('price_levels', 'uq_plev_code', 'UNIQUE KEY `uq_plev_code` (`company_id`,`code`)');
CALL wms_add_fk('price_levels', 'fk_plev_company', 'FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('price_levels', 'fk_plev_currency', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');

-- product_prices
CALL wms_add_column('product_prices', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('product_prices', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('product_prices', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('product_prices', 'price_level_id', '`price_level_id` INT UNSIGNED NOT NULL AFTER `product_id`');
CALL wms_add_column('product_prices', 'price', '`price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `price_level_id`');
CALL wms_add_column('product_prices', 'min_quantity', '`min_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `price`');
CALL wms_add_column('product_prices', 'valid_from', '`valid_from` DATE             NULL DEFAULT NULL AFTER `min_quantity`');
CALL wms_add_column('product_prices', 'valid_to', '`valid_to` DATE             NULL DEFAULT NULL AFTER `valid_from`');
CALL wms_add_column('product_prices', 'is_action', '`is_action` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `valid_to`');
CALL wms_add_column('product_prices', 'note', '`note` VARCHAR(100) NOT NULL DEFAULT '''' AFTER `is_action`');
CALL wms_set_column('product_prices', 'note', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL DEFAULT ''''');
CALL wms_add_column('product_prices', 'created_by', '`created_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `note`');
CALL wms_add_column('product_prices', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('product_prices', 'idx_pp_look', 'KEY `idx_pp_look` (`company_id`,`product_id`,`price_level_id`,`valid_from`)');
CALL wms_add_index('product_prices', 'idx_pp_level', 'KEY `idx_pp_level` (`price_level_id`)');
CALL wms_add_fk('product_prices', 'fk_pp_company', 'FOREIGN KEY (`company_id`)     REFERENCES `companies`(`id`)    ON DELETE CASCADE');
CALL wms_add_fk('product_prices', 'fk_pp_prod', 'FOREIGN KEY (`product_id`)     REFERENCES `products`(`id`)     ON DELETE CASCADE');
CALL wms_add_fk('product_prices', 'fk_pp_level', 'FOREIGN KEY (`price_level_id`) REFERENCES `price_levels`(`id`) ON DELETE CASCADE');

-- stock_layers
CALL wms_add_column('stock_layers', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('stock_layers', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('stock_layers', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('stock_layers', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `warehouse_id`');
CALL wms_add_column('stock_layers', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `product_id`');
CALL wms_set_column('stock_layers', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('stock_layers', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `batch_no`');
CALL wms_add_column('stock_layers', 'orig_quantity', '`orig_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `quantity`');
CALL wms_add_column('stock_layers', 'unit_cost', '`unit_cost` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `orig_quantity`');
CALL wms_add_column('stock_layers', 'received_at', '`received_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `unit_cost`');
CALL wms_add_column('stock_layers', 'document_id', '`document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `received_at`');
CALL wms_add_column('stock_layers', 'is_closed', '`is_closed` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `document_id`');
CALL wms_add_index('stock_layers', 'idx_layer_fifo', 'KEY `idx_layer_fifo` (`company_id`,`warehouse_id`,`product_id`,`is_closed`,`received_at`)');
CALL wms_add_index('stock_layers', 'idx_layer_doc', 'KEY `idx_layer_doc` (`document_id`)');
CALL wms_add_fk('stock_layers', 'fk_layer_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('stock_layers', 'fk_layer_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');
CALL wms_add_fk('stock_layers', 'fk_layer_prod', 'FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE RESTRICT');

-- landed_costs
CALL wms_add_column('landed_costs', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('landed_costs', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('landed_costs', 'document_id', '`document_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('landed_costs', 'kind', '`kind` ENUM(''TRANSPORT'',''CUSTOMS'',''PACKAGING'',''INSURANCE'',''OTHER'') NOT NULL DEFAULT ''TRANSPORT'' AFTER `document_id`');
CALL wms_set_column('landed_costs', 'kind', 'ENUM(''TRANSPORT'',''CUSTOMS'',''PACKAGING'',''INSURANCE'',''OTHER'')', 'ENUM(''TRANSPORT'',''CUSTOMS'',''PACKAGING'',''INSURANCE'',''OTHER'') NOT NULL DEFAULT ''TRANSPORT''');
CALL wms_add_column('landed_costs', 'description', '`description` VARCHAR(120) NOT NULL DEFAULT '''' AFTER `kind`');
CALL wms_set_column('landed_costs', 'description', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL DEFAULT ''''');
CALL wms_add_column('landed_costs', 'partner_id', '`partner_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `description`');
CALL wms_add_column('landed_costs', 'amount', '`amount` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `partner_id`');
CALL wms_add_column('landed_costs', 'currency_id', '`currency_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `amount`');
CALL wms_add_column('landed_costs', 'exchange_rate', '`exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `currency_id`');
CALL wms_add_column('landed_costs', 'split_by', '`split_by` ENUM(''VALUE'',''QUANTITY'',''WEIGHT'',''VOLUME'') NOT NULL DEFAULT ''VALUE'' AFTER `exchange_rate`');
CALL wms_set_column('landed_costs', 'split_by', 'ENUM(''VALUE'',''QUANTITY'',''WEIGHT'',''VOLUME'')', 'ENUM(''VALUE'',''QUANTITY'',''WEIGHT'',''VOLUME'') NOT NULL DEFAULT ''VALUE''');
CALL wms_add_column('landed_costs', 'is_applied', '`is_applied` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `split_by`');
CALL wms_add_column('landed_costs', 'created_by', '`created_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `is_applied`');
CALL wms_add_column('landed_costs', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('landed_costs', 'idx_lc_doc', 'KEY `idx_lc_doc` (`document_id`)');
CALL wms_add_fk('landed_costs', 'fk_lc_company', 'FOREIGN KEY (`company_id`)  REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('landed_costs', 'fk_lc_doc', 'FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE');

-- attachments
CALL wms_add_column('attachments', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('attachments', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('attachments', 'entity', '`entity` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('attachments', 'entity', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('attachments', 'entity_id', '`entity_id` INT UNSIGNED NOT NULL AFTER `entity`');
CALL wms_add_column('attachments', 'file_name', '`file_name` VARCHAR(200) NOT NULL AFTER `entity_id`');
CALL wms_set_column('attachments', 'file_name', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL');
CALL wms_add_column('attachments', 'stored_name', '`stored_name` VARCHAR(100) NOT NULL AFTER `file_name`');
CALL wms_set_column('attachments', 'stored_name', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL');
CALL wms_add_column('attachments', 'mime_type', '`mime_type` VARCHAR(100) NOT NULL DEFAULT '''' AFTER `stored_name`');
CALL wms_set_column('attachments', 'mime_type', 'VARCHAR(100)', 'VARCHAR(100) NOT NULL DEFAULT ''''');
CALL wms_add_column('attachments', 'size_bytes', '`size_bytes` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `mime_type`');
CALL wms_add_column('attachments', 'note', '`note` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `size_bytes`');
CALL wms_set_column('attachments', 'note', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('attachments', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `note`');
CALL wms_add_column('attachments', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('attachments', 'idx_att_entity', 'KEY `idx_att_entity` (`company_id`,`entity`,`entity_id`)');
CALL wms_add_fk('attachments', 'fk_att_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('attachments', 'fk_att_user', 'FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)     ON DELETE RESTRICT');

-- comments
CALL wms_add_column('comments', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('comments', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('comments', 'entity', '`entity` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('comments', 'entity', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('comments', 'entity_id', '`entity_id` INT UNSIGNED NOT NULL AFTER `entity`');
CALL wms_add_column('comments', 'body', '`body` TEXT         NOT NULL AFTER `entity_id`');
CALL wms_add_column('comments', 'is_pinned', '`is_pinned` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `body`');
CALL wms_add_column('comments', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `is_pinned`');
CALL wms_add_column('comments', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('comments', 'edited_at', '`edited_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_index('comments', 'idx_com_entity', 'KEY `idx_com_entity` (`company_id`,`entity`,`entity_id`,`created_at`)');
CALL wms_add_fk('comments', 'fk_com_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('comments', 'fk_com_user', 'FOREIGN KEY (`created_by`) REFERENCES `users`(`id`)     ON DELETE RESTRICT');

-- system_settings
CALL wms_add_column('system_settings', 'skey', '`skey` VARCHAR(80)  NOT NULL FIRST');
CALL wms_set_column('system_settings', 'skey', 'VARCHAR(80)', 'VARCHAR(80)  NOT NULL');
CALL wms_add_column('system_settings', 'svalue', '`svalue` MEDIUMTEXT   NOT NULL AFTER `skey`');
CALL wms_add_column('system_settings', 'updated_at', '`updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `svalue`');

-- user_settings
CALL wms_add_column('user_settings', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('user_settings', 'user_id', '`user_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('user_settings', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `user_id`');
CALL wms_add_column('user_settings', 'skey', '`skey` VARCHAR(120) NOT NULL AFTER `company_id`');
CALL wms_set_column('user_settings', 'skey', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('user_settings', 'svalue', '`svalue` MEDIUMTEXT   NOT NULL AFTER `skey`');
CALL wms_add_column('user_settings', 'updated_at', '`updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `svalue`');
CALL wms_add_index('user_settings', 'uq_us', 'UNIQUE KEY `uq_us` (`user_id`, `company_id`, `skey`)');
CALL wms_add_index('user_settings', 'idx_us_company', 'KEY `idx_us_company` (`company_id`)');
CALL wms_add_fk('user_settings', 'fk_us_user', 'FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)     ON DELETE CASCADE');
CALL wms_add_fk('user_settings', 'fk_us_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- saved_views
CALL wms_add_column('saved_views', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('saved_views', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('saved_views', 'page', '`page` VARCHAR(40)  NOT NULL AFTER `company_id`');
CALL wms_set_column('saved_views', 'page', 'VARCHAR(40)', 'VARCHAR(40)  NOT NULL');
CALL wms_add_column('saved_views', 'grid_index', '`grid_index` TINYINT      NOT NULL DEFAULT 0 AFTER `page`');
CALL wms_add_column('saved_views', 'name', '`name` VARCHAR(80)  NOT NULL AFTER `grid_index`');
CALL wms_set_column('saved_views', 'name', 'VARCHAR(80)', 'VARCHAR(80)  NOT NULL');
CALL wms_add_column('saved_views', 'config', '`config` TEXT         NOT NULL AFTER `name`');
CALL wms_add_column('saved_views', 'is_shared', '`is_shared` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `config`');
CALL wms_add_column('saved_views', 'is_default', '`is_default` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `is_shared`');
CALL wms_add_column('saved_views', 'owner_id', '`owner_id` INT UNSIGNED NOT NULL AFTER `is_default`');
CALL wms_add_column('saved_views', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `owner_id`');
CALL wms_add_column('saved_views', 'updated_at', '`updated_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_index('saved_views', 'idx_sv_look', 'KEY `idx_sv_look` (`company_id`,`page`,`grid_index`)');
CALL wms_add_fk('saved_views', 'fk_sv_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('saved_views', 'fk_sv_owner', 'FOREIGN KEY (`owner_id`)   REFERENCES `users`(`id`)     ON DELETE CASCADE');

-- saved_view_users
CALL wms_add_column('saved_view_users', 'view_id', '`view_id` INT UNSIGNED NOT NULL FIRST');
CALL wms_add_column('saved_view_users', 'user_id', '`user_id` INT UNSIGNED NOT NULL AFTER `view_id`');
CALL wms_add_index('saved_view_users', 'idx_svu_user', 'KEY `idx_svu_user` (`user_id`)');
CALL wms_add_fk('saved_view_users', 'fk_svu_view', 'FOREIGN KEY (`view_id`) REFERENCES `saved_views`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('saved_view_users', 'fk_svu_user', 'FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)       ON DELETE CASCADE');

-- carriers
CALL wms_add_column('carriers', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('carriers', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('carriers', 'code', '`code` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('carriers', 'code', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('carriers', 'name', '`name` VARCHAR(120) NOT NULL AFTER `code`');
CALL wms_set_column('carriers', 'name', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL');
CALL wms_add_column('carriers', 'tracking_url', '`tracking_url` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `name`');
CALL wms_set_column('carriers', 'tracking_url', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('carriers', 'phone', '`phone` VARCHAR(40)  NOT NULL DEFAULT '''' AFTER `tracking_url`');
CALL wms_set_column('carriers', 'phone', 'VARCHAR(40)', 'VARCHAR(40)  NOT NULL DEFAULT ''''');
CALL wms_add_column('carriers', 'note', '`note` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `phone`');
CALL wms_set_column('carriers', 'note', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('carriers', 'is_active', '`is_active` TINYINT(1)   NOT NULL DEFAULT 1 AFTER `note`');
CALL wms_add_index('carriers', 'uq_carrier', 'UNIQUE KEY `uq_carrier` (`company_id`,`code`)');
CALL wms_add_fk('carriers', 'fk_carrier_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- shipments
CALL wms_add_column('shipments', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('shipments', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('shipments', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('shipments', 'number', '`number` VARCHAR(20)  NOT NULL AFTER `warehouse_id`');
CALL wms_set_column('shipments', 'number', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('shipments', 'year_part', '`year_part` SMALLINT UNSIGNED NOT NULL AFTER `number`');
CALL wms_add_column('shipments', 'year_seq', '`year_seq` INT UNSIGNED NOT NULL AFTER `year_part`');
CALL wms_add_column('shipments', 'partner_id', '`partner_id` INT UNSIGNED NOT NULL AFTER `year_seq`');
CALL wms_add_column('shipments', 'carrier_id', '`carrier_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `partner_id`');
CALL wms_add_column('shipments', 'status', '`status` ENUM(''NEW'',''PACKED'',''SHIPPED'',''CANCELLED'') NOT NULL DEFAULT ''NEW'' AFTER `carrier_id`');
CALL wms_set_column('shipments', 'status', 'ENUM(''NEW'',''PACKED'',''SHIPPED'',''CANCELLED'')', 'ENUM(''NEW'',''PACKED'',''SHIPPED'',''CANCELLED'') NOT NULL DEFAULT ''NEW''');
CALL wms_add_column('shipments', 'tracking_no', '`tracking_no` VARCHAR(60)  NOT NULL DEFAULT '''' AFTER `status`');
CALL wms_set_column('shipments', 'tracking_no', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''''');
CALL wms_add_column('shipments', 'package_count', '`package_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `tracking_no`');
CALL wms_add_column('shipments', 'weight_kg', '`weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `package_count`');
CALL wms_add_column('shipments', 'calc_weight_kg', '`calc_weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `weight_kg`');
CALL wms_add_column('shipments', 'doc_count', '`doc_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `calc_weight_kg`');
CALL wms_add_column('shipments', 'total_quantity', '`total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `doc_count`');
CALL wms_add_column('shipments', 'total_value', '`total_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `total_quantity`');
CALL wms_add_column('shipments', 'ship_date', '`ship_date` DATE             NULL DEFAULT NULL AFTER `total_value`');
CALL wms_add_column('shipments', 'note', '`note` VARCHAR(300) NOT NULL DEFAULT '''' AFTER `ship_date`');
CALL wms_set_column('shipments', 'note', 'VARCHAR(300)', 'VARCHAR(300) NOT NULL DEFAULT ''''');
CALL wms_add_column('shipments', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `note`');
CALL wms_add_column('shipments', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('shipments', 'packed_by', '`packed_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('shipments', 'packed_at', '`packed_at` DATETIME         NULL DEFAULT NULL AFTER `packed_by`');
CALL wms_add_column('shipments', 'shipped_by', '`shipped_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `packed_at`');
CALL wms_add_column('shipments', 'shipped_at', '`shipped_at` DATETIME         NULL DEFAULT NULL AFTER `shipped_by`');
CALL wms_add_index('shipments', 'uq_ship_no', 'UNIQUE KEY `uq_ship_no` (`company_id`,`number`)');
CALL wms_add_index('shipments', 'idx_ship_open', 'KEY `idx_ship_open` (`company_id`,`status`,`ship_date`)');
CALL wms_add_index('shipments', 'idx_ship_track', 'KEY `idx_ship_track` (`company_id`,`tracking_no`)');
CALL wms_add_fk('shipments', 'fk_ship_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('shipments', 'fk_ship_partner', 'FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`)');

-- shipment_documents
CALL wms_add_column('shipment_documents', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('shipment_documents', 'shipment_id', '`shipment_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('shipment_documents', 'document_id', '`document_id` INT UNSIGNED NOT NULL AFTER `shipment_id`');
CALL wms_add_column('shipment_documents', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `document_id`');
CALL wms_add_index('shipment_documents', 'uq_sd', 'UNIQUE KEY `uq_sd` (`shipment_id`,`document_id`)');
CALL wms_add_index('shipment_documents', 'idx_sd_doc', 'KEY `idx_sd_doc` (`document_id`)');
CALL wms_add_fk('shipment_documents', 'fk_sd_ship', 'FOREIGN KEY (`shipment_id`) REFERENCES `shipments`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('shipment_documents', 'fk_sd_doc', 'FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE');

-- product_components
CALL wms_add_column('product_components', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('product_components', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('product_components', 'parent_product_id', '`parent_product_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('product_components', 'component_product_id', '`component_product_id` INT UNSIGNED NOT NULL AFTER `parent_product_id`');
CALL wms_add_column('product_components', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 1 AFTER `component_product_id`');
CALL wms_add_column('product_components', 'note', '`note` VARCHAR(120) NOT NULL DEFAULT '''' AFTER `quantity`');
CALL wms_set_column('product_components', 'note', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL DEFAULT ''''');
CALL wms_add_column('product_components', 'sort_order', '`sort_order` INT UNSIGNED NOT NULL DEFAULT 10 AFTER `note`');
CALL wms_add_index('product_components', 'uq_pc', 'UNIQUE KEY `uq_pc` (`parent_product_id`,`component_product_id`)');
CALL wms_add_index('product_components', 'idx_pc_comp', 'KEY `idx_pc_comp` (`component_product_id`)');
CALL wms_add_fk('product_components', 'fk_pc_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('product_components', 'fk_pc_parent', 'FOREIGN KEY (`parent_product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('product_components', 'fk_pc_comp', 'FOREIGN KEY (`component_product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE');

-- kit_operations
CALL wms_add_column('kit_operations', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('kit_operations', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('kit_operations', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('kit_operations', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `warehouse_id`');
CALL wms_add_column('kit_operations', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('kit_operations', 'direction', '`direction` ENUM(''ASSEMBLE'',''DISASSEMBLE'') NOT NULL DEFAULT ''ASSEMBLE'' AFTER `quantity`');
CALL wms_set_column('kit_operations', 'direction', 'ENUM(''ASSEMBLE'',''DISASSEMBLE'')', 'ENUM(''ASSEMBLE'',''DISASSEMBLE'') NOT NULL DEFAULT ''ASSEMBLE''');
CALL wms_add_column('kit_operations', 'out_document_id', '`out_document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `direction`');
CALL wms_add_column('kit_operations', 'in_document_id', '`in_document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `out_document_id`');
CALL wms_add_column('kit_operations', 'total_value', '`total_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `in_document_id`');
CALL wms_add_column('kit_operations', 'note', '`note` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `total_value`');
CALL wms_set_column('kit_operations', 'note', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('kit_operations', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `note`');
CALL wms_add_column('kit_operations', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('kit_operations', 'idx_ko_look', 'KEY `idx_ko_look` (`company_id`,`warehouse_id`,`created_at`)');
CALL wms_add_index('kit_operations', 'idx_ko_prod', 'KEY `idx_ko_prod` (`product_id`)');
CALL wms_add_fk('kit_operations', 'fk_ko_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('kit_operations', 'fk_ko_prod', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE');

-- serial_numbers
CALL wms_add_column('serial_numbers', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('serial_numbers', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('serial_numbers', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('serial_numbers', 'serial_no', '`serial_no` VARCHAR(60)  NOT NULL AFTER `product_id`');
CALL wms_set_column('serial_numbers', 'serial_no', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL');
CALL wms_add_column('serial_numbers', 'status', '`status` ENUM(''IN_STOCK'',''SHIPPED'',''SCRAPPED'') NOT NULL DEFAULT ''IN_STOCK'' AFTER `serial_no`');
CALL wms_set_column('serial_numbers', 'status', 'ENUM(''IN_STOCK'',''SHIPPED'',''SCRAPPED'')', 'ENUM(''IN_STOCK'',''SHIPPED'',''SCRAPPED'') NOT NULL DEFAULT ''IN_STOCK''');
CALL wms_add_column('serial_numbers', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `status`');
CALL wms_add_column('serial_numbers', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `warehouse_id`');
CALL wms_add_column('serial_numbers', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `location_id`');
CALL wms_set_column('serial_numbers', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('serial_numbers', 'in_document_id', '`in_document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `batch_no`');
CALL wms_add_column('serial_numbers', 'in_date', '`in_date` DATE             NULL DEFAULT NULL AFTER `in_document_id`');
CALL wms_add_column('serial_numbers', 'out_document_id', '`out_document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `in_date`');
CALL wms_add_column('serial_numbers', 'out_date', '`out_date` DATE             NULL DEFAULT NULL AFTER `out_document_id`');
CALL wms_add_column('serial_numbers', 'note', '`note` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `out_date`');
CALL wms_set_column('serial_numbers', 'note', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('serial_numbers', 'created_by', '`created_by` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `note`');
CALL wms_add_column('serial_numbers', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('serial_numbers', 'updated_at', '`updated_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_index('serial_numbers', 'uq_sn', 'UNIQUE KEY `uq_sn` (`company_id`,`product_id`,`serial_no`)');
CALL wms_add_index('serial_numbers', 'idx_sn_look', 'KEY `idx_sn_look` (`company_id`,`serial_no`)');
CALL wms_add_index('serial_numbers', 'idx_sn_stock', 'KEY `idx_sn_stock` (`company_id`,`status`,`warehouse_id`)');
CALL wms_add_fk('serial_numbers', 'fk_sn_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('serial_numbers', 'fk_sn_prod', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE');

-- document_item_serials
CALL wms_add_column('document_item_serials', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('document_item_serials', 'document_id', '`document_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('document_item_serials', 'document_item_id', '`document_item_id` INT UNSIGNED NOT NULL AFTER `document_id`');
CALL wms_add_column('document_item_serials', 'serial_id', '`serial_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `document_item_id`');
CALL wms_add_column('document_item_serials', 'serial_no', '`serial_no` VARCHAR(60)  NOT NULL AFTER `serial_id`');
CALL wms_set_column('document_item_serials', 'serial_no', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL');
CALL wms_add_column('document_item_serials', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `serial_no`');
CALL wms_add_index('document_item_serials', 'uq_dis', 'UNIQUE KEY `uq_dis` (`document_item_id`,`serial_no`)');
CALL wms_add_index('document_item_serials', 'idx_dis_doc', 'KEY `idx_dis_doc` (`document_id`)');
CALL wms_add_index('document_item_serials', 'idx_dis_sn', 'KEY `idx_dis_sn` (`serial_no`)');
CALL wms_add_fk('document_item_serials', 'fk_dis_doc', 'FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('document_item_serials', 'fk_dis_item', 'FOREIGN KEY (`document_item_id`) REFERENCES `document_items`(`id`) ON DELETE CASCADE');

-- claims
CALL wms_add_column('claims', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('claims', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('claims', 'number', '`number` VARCHAR(20)  NOT NULL AFTER `company_id`');
CALL wms_set_column('claims', 'number', 'VARCHAR(20)', 'VARCHAR(20)  NOT NULL');
CALL wms_add_column('claims', 'year_part', '`year_part` SMALLINT UNSIGNED NOT NULL AFTER `number`');
CALL wms_add_column('claims', 'year_seq', '`year_seq` INT UNSIGNED NOT NULL AFTER `year_part`');
CALL wms_add_column('claims', 'kind', '`kind` ENUM(''CUSTOMER'',''SUPPLIER'') NOT NULL DEFAULT ''CUSTOMER'' AFTER `year_seq`');
CALL wms_set_column('claims', 'kind', 'ENUM(''CUSTOMER'',''SUPPLIER'')', 'ENUM(''CUSTOMER'',''SUPPLIER'') NOT NULL DEFAULT ''CUSTOMER''');
CALL wms_add_column('claims', 'partner_id', '`partner_id` INT UNSIGNED NOT NULL AFTER `kind`');
CALL wms_add_column('claims', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `partner_id`');
CALL wms_add_column('claims', 'status', '`status` ENUM(''NEW'',''REVIEW'',''APPROVED'',''REJECTED'',''CLOSED'',''CANCELLED'') AFTER `warehouse_id`');
CALL wms_set_column('claims', 'status', 'ENUM(''NEW'',''REVIEW'',''APPROVED'',''REJECTED'',''CLOSED'',''CANCELLED'')', 'ENUM(''NEW'',''REVIEW'',''APPROVED'',''REJECTED'',''CLOSED'',''CANCELLED'')');
CALL wms_add_column('claims', 'resolution', '`resolution` ENUM('''',''STOCK'',''WRITE_OFF'',''TO_SUPPLIER'',''TO_CUSTOMER'' AFTER `status`');
CALL wms_add_column('claims', 'reason', '`reason` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `resolution`');
CALL wms_set_column('claims', 'reason', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('claims', 'claim_date', '`claim_date` DATE         NOT NULL AFTER `reason`');
CALL wms_add_column('claims', 'ext_number', '`ext_number` VARCHAR(40)  NOT NULL DEFAULT '''' AFTER `claim_date`');
CALL wms_set_column('claims', 'ext_number', 'VARCHAR(40)', 'VARCHAR(40)  NOT NULL DEFAULT ''''');
CALL wms_add_column('claims', 'item_count', '`item_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `ext_number`');
CALL wms_add_column('claims', 'total_quantity', '`total_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `item_count`');
CALL wms_add_column('claims', 'total_value', '`total_value` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `total_quantity`');
CALL wms_add_column('claims', 'note', '`note` VARCHAR(500) NOT NULL DEFAULT '''' AFTER `total_value`');
CALL wms_set_column('claims', 'note', 'VARCHAR(500)', 'VARCHAR(500) NOT NULL DEFAULT ''''');
CALL wms_add_column('claims', 'close_note', '`close_note` VARCHAR(500) NOT NULL DEFAULT '''' AFTER `note`');
CALL wms_set_column('claims', 'close_note', 'VARCHAR(500)', 'VARCHAR(500) NOT NULL DEFAULT ''''');
CALL wms_add_column('claims', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `close_note`');
CALL wms_add_column('claims', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('claims', 'closed_by', '`closed_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('claims', 'closed_at', '`closed_at` DATETIME         NULL DEFAULT NULL AFTER `closed_by`');
CALL wms_add_index('claims', 'uq_claim_no', 'UNIQUE KEY `uq_claim_no` (`company_id`,`number`)');
CALL wms_add_index('claims', 'idx_claim_open', 'KEY `idx_claim_open` (`company_id`,`status`,`claim_date`)');
CALL wms_add_index('claims', 'idx_claim_partner', 'KEY `idx_claim_partner` (`partner_id`)');
CALL wms_add_fk('claims', 'fk_claim_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('claims', 'fk_claim_partner', 'FOREIGN KEY (`partner_id`) REFERENCES `partners`(`id`)');

-- claim_items
CALL wms_add_column('claim_items', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('claim_items', 'claim_id', '`claim_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('claim_items', 'line_no', '`line_no` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `claim_id`');
CALL wms_add_column('claim_items', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `line_no`');
CALL wms_add_column('claim_items', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('claim_items', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `location_id`');
CALL wms_set_column('claim_items', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('claim_items', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `batch_no`');
CALL wms_add_column('claim_items', 'unit_price', '`unit_price` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `quantity`');
CALL wms_add_column('claim_items', 'defect', '`defect` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `unit_price`');
CALL wms_set_column('claim_items', 'defect', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_index('claim_items', 'idx_ci_claim', 'KEY `idx_ci_claim` (`claim_id`)');
CALL wms_add_fk('claim_items', 'fk_ci_claim', 'FOREIGN KEY (`claim_id`) REFERENCES `claims`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('claim_items', 'fk_ci_prod', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)');

-- app_errors
CALL wms_add_column('app_errors', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('app_errors', 'error_hash', '`error_hash` CHAR(32)     NOT NULL AFTER `id`');
CALL wms_add_column('app_errors', 'kind', '`kind` ENUM(''EXCEPTION'',''DB'',''MAIL'',''WARNING'') NOT NULL DEFAULT ''EXCEPTION'' AFTER `error_hash`');
CALL wms_set_column('app_errors', 'kind', 'ENUM(''EXCEPTION'',''DB'',''MAIL'',''WARNING'')', 'ENUM(''EXCEPTION'',''DB'',''MAIL'',''WARNING'') NOT NULL DEFAULT ''EXCEPTION''');
CALL wms_add_column('app_errors', 'message', '`message` VARCHAR(500) NOT NULL AFTER `kind`');
CALL wms_set_column('app_errors', 'message', 'VARCHAR(500)', 'VARCHAR(500) NOT NULL');
CALL wms_add_column('app_errors', 'last_message', '`last_message` VARCHAR(500) NOT NULL DEFAULT '''' AFTER `message`');
CALL wms_set_column('app_errors', 'last_message', 'VARCHAR(500)', 'VARCHAR(500) NOT NULL DEFAULT ''''');
CALL wms_add_column('app_errors', 'file_path', '`file_path` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `last_message`');
CALL wms_set_column('app_errors', 'file_path', 'VARCHAR(255)', 'VARCHAR(255) NOT NULL DEFAULT ''''');
CALL wms_add_column('app_errors', 'line_no', '`line_no` INT          NOT NULL DEFAULT 0 AFTER `file_path`');
CALL wms_add_column('app_errors', 'trace', '`trace` TEXT             NULL AFTER `line_no`');
CALL wms_add_column('app_errors', 'last_page', '`last_page` VARCHAR(60)  NOT NULL DEFAULT '''' AFTER `trace`');
CALL wms_set_column('app_errors', 'last_page', 'VARCHAR(60)', 'VARCHAR(60)  NOT NULL DEFAULT ''''');
CALL wms_add_column('app_errors', 'company_id', '`company_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `last_page`');
CALL wms_add_column('app_errors', 'last_user_id', '`last_user_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `company_id`');
CALL wms_add_column('app_errors', 'hit_count', '`hit_count` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `last_user_id`');
CALL wms_add_column('app_errors', 'first_seen', '`first_seen` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `hit_count`');
CALL wms_add_column('app_errors', 'last_seen', '`last_seen` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `first_seen`');
CALL wms_add_column('app_errors', 'is_resolved', '`is_resolved` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `last_seen`');
CALL wms_add_column('app_errors', 'resolved_by', '`resolved_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `is_resolved`');
CALL wms_add_column('app_errors', 'resolved_at', '`resolved_at` DATETIME         NULL DEFAULT NULL AFTER `resolved_by`');
CALL wms_add_column('app_errors', 'resolve_note', '`resolve_note` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `resolved_at`');
CALL wms_set_column('app_errors', 'resolve_note', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('app_errors', 'notified_at', '`notified_at` DATETIME         NULL DEFAULT NULL AFTER `resolve_note`');
CALL wms_add_index('app_errors', 'uq_err_hash', 'UNIQUE KEY `uq_err_hash` (`error_hash`)');
CALL wms_add_index('app_errors', 'idx_err_open', 'KEY `idx_err_open` (`is_resolved`,`last_seen`)');
CALL wms_add_index('app_errors', 'idx_err_kind', 'KEY `idx_err_kind` (`kind`,`last_seen`)');

-- stock_blocks
CALL wms_add_column('stock_blocks', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('stock_blocks', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('stock_blocks', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('stock_blocks', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `warehouse_id`');
CALL wms_add_column('stock_blocks', 'location_id', '`location_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `product_id`');
CALL wms_add_column('stock_blocks', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `location_id`');
CALL wms_set_column('stock_blocks', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('stock_blocks', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `batch_no`');
CALL wms_add_column('stock_blocks', 'kind', '`kind` ENUM(''QUARANTINE'',''DAMAGED'',''HOLD'',''EXPIRED'',''RECALL'') NOT NULL DEFAULT ''QUARANTINE'' AFTER `quantity`');
CALL wms_set_column('stock_blocks', 'kind', 'ENUM(''QUARANTINE'',''DAMAGED'',''HOLD'',''EXPIRED'',''RECALL'')', 'ENUM(''QUARANTINE'',''DAMAGED'',''HOLD'',''EXPIRED'',''RECALL'') NOT NULL DEFAULT ''QUARANTINE''');
CALL wms_add_column('stock_blocks', 'reason', '`reason` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `kind`');
CALL wms_set_column('stock_blocks', 'reason', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_column('stock_blocks', 'status', '`status` ENUM(''ACTIVE'',''RELEASED'',''WRITTEN_OFF'') NOT NULL DEFAULT ''ACTIVE'' AFTER `reason`');
CALL wms_set_column('stock_blocks', 'status', 'ENUM(''ACTIVE'',''RELEASED'',''WRITTEN_OFF'')', 'ENUM(''ACTIVE'',''RELEASED'',''WRITTEN_OFF'') NOT NULL DEFAULT ''ACTIVE''');
CALL wms_add_column('stock_blocks', 'claim_id', '`claim_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `status`');
CALL wms_add_column('stock_blocks', 'document_id', '`document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `claim_id`');
CALL wms_add_column('stock_blocks', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `document_id`');
CALL wms_add_column('stock_blocks', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('stock_blocks', 'closed_by', '`closed_by` INT UNSIGNED     NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('stock_blocks', 'closed_at', '`closed_at` DATETIME         NULL DEFAULT NULL AFTER `closed_by`');
CALL wms_add_column('stock_blocks', 'close_note', '`close_note` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `closed_at`');
CALL wms_set_column('stock_blocks', 'close_note', 'VARCHAR(200)', 'VARCHAR(200) NOT NULL DEFAULT ''''');
CALL wms_add_index('stock_blocks', 'idx_sb_look', 'KEY `idx_sb_look` (`company_id`,`warehouse_id`,`product_id`,`status`)');
CALL wms_add_index('stock_blocks', 'idx_sb_status', 'KEY `idx_sb_status` (`company_id`,`status`,`created_at`)');
CALL wms_add_index('stock_blocks', 'idx_sb_claim', 'KEY `idx_sb_claim` (`claim_id`)');
CALL wms_add_fk('stock_blocks', 'fk_sb_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');
CALL wms_add_fk('stock_blocks', 'fk_sb_prod', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE');

-- pick_waves
CALL wms_add_column('pick_waves', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('pick_waves', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('pick_waves', 'warehouse_id', '`warehouse_id` INT UNSIGNED NOT NULL AFTER `company_id`');
CALL wms_add_column('pick_waves', 'number', '`number` VARCHAR(30)  NOT NULL AFTER `warehouse_id`');
CALL wms_set_column('pick_waves', 'number', 'VARCHAR(30)', 'VARCHAR(30)  NOT NULL');
CALL wms_add_column('pick_waves', 'status', '`status` ENUM(''OPEN'',''PICKING'',''DONE'',''CANCELLED'') NOT NULL DEFAULT ''OPEN'' AFTER `number`');
CALL wms_set_column('pick_waves', 'status', 'ENUM(''OPEN'',''PICKING'',''DONE'',''CANCELLED'')', 'ENUM(''OPEN'',''PICKING'',''DONE'',''CANCELLED'') NOT NULL DEFAULT ''OPEN''');
CALL wms_add_column('pick_waves', 'strategy', '`strategy` ENUM(''BY_LOCATION'',''BY_DOCUMENT'',''BY_PRODUCT'') NOT NULL DEFAULT ''BY_LOCATION'' AFTER `status`');
CALL wms_set_column('pick_waves', 'strategy', 'ENUM(''BY_LOCATION'',''BY_DOCUMENT'',''BY_PRODUCT'')', 'ENUM(''BY_LOCATION'',''BY_DOCUMENT'',''BY_PRODUCT'') NOT NULL DEFAULT ''BY_LOCATION''');
CALL wms_add_column('pick_waves', 'doc_count', '`doc_count` INT          NOT NULL DEFAULT 0 AFTER `strategy`');
CALL wms_add_column('pick_waves', 'line_count', '`line_count` INT          NOT NULL DEFAULT 0 AFTER `doc_count`');
CALL wms_add_column('pick_waves', 'assigned_to', '`assigned_to` INT UNSIGNED     NULL DEFAULT NULL AFTER `line_count`');
CALL wms_add_column('pick_waves', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `assigned_to`');
CALL wms_add_column('pick_waves', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_column('pick_waves', 'started_at', '`started_at` DATETIME         NULL DEFAULT NULL AFTER `created_at`');
CALL wms_add_column('pick_waves', 'closed_at', '`closed_at` DATETIME         NULL DEFAULT NULL AFTER `started_at`');
CALL wms_add_index('pick_waves', 'uq_wave_number', 'UNIQUE KEY `uq_wave_number` (`company_id`,`number`)');
CALL wms_add_index('pick_waves', 'idx_wave_status', 'KEY `idx_wave_status` (`company_id`,`status`)');
CALL wms_add_fk('pick_waves', 'fk_wave_company', 'FOREIGN KEY (`company_id`)   REFERENCES `companies`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('pick_waves', 'fk_wave_wh', 'FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT');

-- pallets
CALL wms_add_column('pallets', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('pallets', 'company_id', '`company_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('pallets', 'sscc', '`sscc` VARCHAR(18)  NOT NULL AFTER `company_id`');
CALL wms_set_column('pallets', 'sscc', 'VARCHAR(18)', 'VARCHAR(18)  NOT NULL');
CALL wms_add_column('pallets', 'warehouse_id', '`warehouse_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `sscc`');
CALL wms_add_column('pallets', 'location_id', '`location_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `warehouse_id`');
CALL wms_add_column('pallets', 'document_id', '`document_id` INT UNSIGNED     NULL DEFAULT NULL AFTER `location_id`');
CALL wms_add_column('pallets', 'status', '`status` ENUM(''OPEN'',''CLOSED'',''SHIPPED'') NOT NULL DEFAULT ''OPEN'' AFTER `document_id`');
CALL wms_set_column('pallets', 'status', 'ENUM(''OPEN'',''CLOSED'',''SHIPPED'')', 'ENUM(''OPEN'',''CLOSED'',''SHIPPED'') NOT NULL DEFAULT ''OPEN''');
CALL wms_add_column('pallets', 'weight_kg', '`weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `status`');
CALL wms_add_column('pallets', 'note', '`note` VARCHAR(120) NOT NULL DEFAULT '''' AFTER `weight_kg`');
CALL wms_set_column('pallets', 'note', 'VARCHAR(120)', 'VARCHAR(120) NOT NULL DEFAULT ''''');
CALL wms_add_column('pallets', 'created_by', '`created_by` INT UNSIGNED NOT NULL AFTER `note`');
CALL wms_add_column('pallets', 'created_at', '`created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`');
CALL wms_add_index('pallets', 'uq_pallet_sscc', 'UNIQUE KEY `uq_pallet_sscc` (`company_id`,`sscc`)');
CALL wms_add_index('pallets', 'idx_pallet_loc', 'KEY `idx_pallet_loc` (`location_id`)');
CALL wms_add_fk('pallets', 'fk_pallet_company', 'FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE');

-- pallet_items
CALL wms_add_column('pallet_items', 'id', '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST');
CALL wms_add_column('pallet_items', 'pallet_id', '`pallet_id` INT UNSIGNED NOT NULL AFTER `id`');
CALL wms_add_column('pallet_items', 'product_id', '`product_id` INT UNSIGNED NOT NULL AFTER `pallet_id`');
CALL wms_add_column('pallet_items', 'batch_no', '`batch_no` VARCHAR(50)  NOT NULL DEFAULT '''' AFTER `product_id`');
CALL wms_set_column('pallet_items', 'batch_no', 'VARCHAR(50)', 'VARCHAR(50)  NOT NULL DEFAULT ''''');
CALL wms_add_column('pallet_items', 'quantity', '`quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `batch_no`');
CALL wms_add_index('pallet_items', 'idx_pi_pallet', 'KEY `idx_pi_pallet` (`pallet_id`)');
CALL wms_add_fk('pallet_items', 'fk_pi_pallet', 'FOREIGN KEY (`pallet_id`)  REFERENCES `pallets`(`id`)  ON DELETE CASCADE');
CALL wms_add_fk('pallet_items', 'fk_pi_prod', 'FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE');


-- =====================================================================
--  3. ZÁKLADNÉ ÚDAJE
--     Číselníky, práva a prvá spoločnosť. Všetko cez INSERT IGNORE,
--     takže na existujúcej databáze sa nič neprepíše.
-- =====================================================================

INSERT IGNORE INTO `units` (`code`,`name`,`decimals`) VALUES
('ks','Kus',0),('bal','Balenie',0),('pal','Paleta',0),('kg','Kilogram',3),
('g','Gram',3),('l','Liter',3),('m','Meter',3),('m2','Meter štvorcový',3),
('m3','Meter kubický',3),('hod','Hodina',2);

INSERT IGNORE INTO `permissions` (`code`,`name`,`module`) VALUES
('dashboard.view','Zobrazenie prehľadu','Systém'),
('product.view','Tovar - zobrazenie','Číselníky'),
('product.edit','Tovar - editácia','Číselníky'),
('product.delete','Tovar - mazanie','Číselníky'),
('scan.product_new','Skener – zakladanie skladovej karty','Číselníky'),
('scan.location_new','Skener – zakladanie lokácie (regálu)','Číselníky'),
('order.view','Objednávky - zobrazenie','Objednávky'),
('order.edit','Objednávky - editácia','Objednávky'),
('order.delete','Objednávky - mazanie','Objednávky'),
('partner.view','Partneri - zobrazenie','Číselníky'),
('partner.edit','Partneri - editácia','Číselníky'),
('warehouse.view','Sklady - zobrazenie','Číselníky'),
('warehouse.edit','Sklady - editácia','Číselníky'),
('doc.in.view','Príjemky - zobrazenie','Doklady'),
('doc.in.edit','Príjemky - vytváranie a editácia','Doklady'),
('doc.in.post','Príjemky - realizácia na sklad','Doklady'),
('doc.in.cancel','Príjemky - storno','Doklady'),
('doc.out.view','Výdajky - zobrazenie','Doklady'),
('doc.out.edit','Výdajky - vytváranie a editácia','Doklady'),
('doc.out.post','Výdajky - realizácia na sklad','Doklady'),
('doc.out.cancel','Výdajky - storno','Doklady'),
('scan.doc_items','Skener – pridávanie tovaru na príjemku a výdajku','Doklady'),
('doc.transfer.view','Prevodky - zobrazenie','Doklady'),
('doc.transfer.edit','Prevodky - vytváranie a editácia','Doklady'),
('doc.transfer.post','Prevodky - realizácia na sklad','Doklady'),
('doc.transfer.cancel','Prevodky - storno','Doklady'),
('doc.delete','Doklady - mazanie rozpracovaných','Doklady'),
('doc.multiply','Doklady - multiplikácia a kopírovanie','Doklady'),
('stock.view','Stav skladu','Sklad'),
('movement.view','História pohybov','Sklad'),
('inventory.view','Inventúra - zobrazenie','Inventúra'),
('inventory.edit','Inventúra - vytváranie a zápis','Inventúra'),
('inventory.close','Inventúra - uzavretie a zaúčtovanie','Inventúra'),
('report.view','Prehľady a reporty','Prehľady'),
('admin.users','Správa používateľov','Správa'),
('admin.roles','Správa rolí a práv','Správa'),
('admin.company','Nastavenia spoločnosti','Správa'),
('admin.series','Číselné rady','Správa'),
('admin.audit','Auditný denník','Správa'),
('currency.view','Meny a kurzy - zobrazenie','Číselníky'),
('currency.edit','Meny a kurzy - editácia','Číselníky'),
('price.view','Cenové úrovne - zobrazenie','Číselníky'),
('price.edit','Cenové úrovne - editácia','Číselníky'),
('unit.view','Merné jednotky - zobrazenie','Číselníky'),
('unit.edit','Merné jednotky - editácia','Číselníky'),
('sales.view','Odberateľské objednávky - zobrazenie','Predaj'),
('sales.edit','Odberateľské objednávky - editácia','Predaj'),
('product.bulk','Hromadné zmeny skladových kariet','Sklad'),
('cost.edit','Súvisiace náklady na príjemke','Sklad'),
('wave.view','Vlnové vychystávanie - zobrazenie','Sklad'),
('wave.edit','Vlnové vychystávanie - editácia','Sklad'),
('pallet.edit','Palety a SSCC','Sklad'),
('attach.view','Prílohy a komentáre - zobrazenie','Ostatné'),
('attach.edit','Prílohy a komentáre - editácia','Ostatné'),
('stock.block','Blokovanie zásoby (karanténa)','Sklad'),
('stock.negative','Výdaj do mínusu (tovar s povoleným mínusom na karte)','Sklad'),
('claim.view','Reklamácie – prehľad','Sklad'),
('serial.view','Sériové čísla – vyhľadávanie','Sklad'),
('kit.edit','Montáž a rozobranie sád','Sklad'),
('shipment.view','Expedícia – prehľad','Sklad'),
('shipment.edit','Expedícia – balenie a odosielanie','Sklad'),
('claim.edit','Reklamácie – zakladanie a vybavenie','Sklad'),
('admin.errors','Chyby aplikácie','Správa'),
('admin.license','Licencia, názov a logo systému','Správa'),
('data.reset','Vymazanie a reset dát skladu','Správa'),
('price.purchase','Zobrazenie nákupných a obstarávacích cien','Sklad'),
('export.accounting','Export do účtovníctva','Ostatné');

INSERT IGNORE INTO `roles` (`company_id`,`code`,`name`,`description`,`is_system`)
SELECT NULL, v.code, v.name, v.descr, 1 FROM (
  SELECT 'ADMIN' AS code, 'Administrátor' AS name, 'Plný prístup ku všetkým funkciám' AS descr
  UNION ALL SELECT 'MANAZER', 'Vedúci skladu', 'Doklady, inventúra, prehľady, číselníky'
  UNION ALL SELECT 'SKLADNIK', 'Skladník', 'Príjem, výdaj, inventúrny zápis'
  UNION ALL SELECT 'CITATEL', 'Čitateľ', 'Iba čítanie'
) v
WHERE NOT EXISTS (SELECT 1 FROM `roles` x WHERE x.company_id IS NULL AND x.code = v.code);

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p WHERE r.code='ADMIN' AND r.company_id IS NULL;

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code='MANAZER' AND r.company_id IS NULL
  -- predvolené práva len pre novú rolu; úpravy správcu aktualizácia neprepíše
  AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.role_id = r.id)
  AND p.module <> 'Správa';

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code='SKLADNIK' AND r.company_id IS NULL
  -- predvolené práva len pre novú rolu; úpravy správcu aktualizácia neprepíše
  AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.role_id = r.id)
  AND p.code IN (
 'dashboard.view','product.view','partner.view','warehouse.view',
 'doc.in.view','doc.in.edit','doc.in.post','doc.out.view','doc.out.edit','doc.out.post',
 'doc.transfer.view','doc.transfer.edit','doc.transfer.post','doc.multiply',
 'stock.view','movement.view','inventory.view','inventory.edit','report.view','order.view');

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code='CITATEL' AND r.company_id IS NULL
  -- predvolené práva len pre novú rolu; úpravy správcu aktualizácia neprepíše
  AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.role_id = r.id)
  AND p.code IN (
 'dashboard.view','product.view','partner.view','warehouse.view','doc.in.view',
 'doc.out.view','doc.transfer.view','stock.view','movement.view','inventory.view','report.view','order.view');


-- =====================================================================
--  4. DOPOČTY A ČÍSELNÍKY ZO STARŠÍCH VERZIÍ
--     Potrebné len pri aktualizácii z predchádzajúcej verzie. Na novej
--     databáze nemajú čo meniť – buď sú to INSERT IGNORE, alebo dopočet
--     nad prázdnou množinou.
-- =====================================================================

-- z migrate_005_orders.sql
INSERT IGNORE INTO `permissions` (`code`,`name`,`module`) VALUES
('order.view','Objednávky - zobrazenie','Objednávky'),
('order.edit','Objednávky - editácia','Objednávky'),
('order.delete','Objednávky - mazanie','Objednávky');

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code = 'ADMIN' AND p.module = 'Objednávky';

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code = 'MANAZER' AND p.module = 'Objednávky';

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code IN ('SKLADNIK','CITATEL') AND p.code = 'order.view';

-- z migrate_006_purchasing.sql
INSERT IGNORE INTO `product_barcodes` (`company_id`,`product_id`,`code`,`pack_qty`,`note`)
SELECT p.company_id, p.id, p.ean, 1, 'EAN z karty'
FROM `products` p WHERE p.ean IS NOT NULL AND p.ean <> '';

-- z migrate_011_erp.sql
INSERT IGNORE INTO `permissions` (`code`, `name`, `module`) VALUES
  ('currency.view',  'Meny a kurzy – zobrazenie', 'Číselníky'),
  ('currency.edit',  'Meny a kurzy – úprava',     'Číselníky'),
  ('price.view',     'Cenové úrovne – zobrazenie','Číselníky'),
  ('price.edit',     'Cenové úrovne – úprava',    'Číselníky'),
  ('unit.view',      'Merné jednotky – zobrazenie','Číselníky'),
  ('unit.edit',      'Merné jednotky – úprava',   'Číselníky'),
  ('sales.view',     'Odberateľské objednávky – zobrazenie', 'Predaj'),
  ('sales.edit',     'Odberateľské objednávky – úprava',     'Predaj'),
  ('product.bulk',   'Hromadné zmeny skladových kariet',     'Sklad'),
  ('cost.edit',      'Súvisiace náklady na príjemke',        'Sklad'),
  ('wave.view',      'Vlnové vychystávanie – zobrazenie',    'Sklad'),
  ('wave.edit',      'Vlnové vychystávanie – úprava',        'Sklad'),
  ('pallet.edit',    'Palety a SSCC',                        'Sklad'),
  ('attach.view',    'Prílohy a komentáre – zobrazenie',     'Ostatné'),
  ('attach.edit',    'Prílohy a komentáre – úprava',         'Ostatné'),
  ('export.accounting', 'Export do účtovníctva',             'Ostatné');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r
  CROSS JOIN `permissions` p
 WHERE r.`is_system` = 1
   AND r.`code` = 'ADMIN'
   AND p.`code` IN ('currency.view','currency.edit','price.view','price.edit',
                    'unit.view','unit.edit','sales.view','sales.edit',
                    'product.bulk','cost.edit','wave.view','wave.edit',
                    'pallet.edit','attach.view','attach.edit','export.accounting');

UPDATE `roles` SET `perms_version` = `perms_version` + 1;

INSERT IGNORE INTO `currencies` (`company_id`, `code`, `name`, `symbol`, `decimals`, `unit`, `is_home`, `sort_order`)
SELECT c.`id`, 'EUR', 'Euro', '€', 2, 1, 1, 1 FROM `companies` c;

UPDATE `companies` c
   SET c.`home_currency_id` = (SELECT x.`id` FROM `currencies` x
                                WHERE x.`company_id` = c.`id` AND x.`code` = 'EUR' LIMIT 1)
 WHERE c.`home_currency_id` IS NULL;

INSERT IGNORE INTO `price_levels` (`company_id`, `code`, `name`, `kind`, `value`, `is_default`, `sort_order`)
SELECT c.`id`, 'ZAKL', 'Základná predajná cena', 'FIXED', 0, 1, 1 FROM `companies` c;

-- z migrate_013_order_status.sql
UPDATE `orders` o
   SET o.`status` = 'CONFIRMED'
 WHERE o.`status` = ''
   AND o.`order_type` = 'SALES'
   AND EXISTS (SELECT 1 FROM `order_items` oi
                WHERE oi.`order_id` = o.`id` AND oi.`reserved_quantity` > 0);

UPDATE `orders`
   SET `status` = 'DRAFT'
 WHERE `status` = '';

-- z migrate_014_blocking.sql
UPDATE `stock_items` si
   SET si.`blocked_quantity` = COALESCE((
         SELECT SUM(sb.`quantity`) FROM `stock_blocks` sb
          WHERE sb.`company_id` = si.`company_id`
            AND sb.`warehouse_id` = si.`warehouse_id`
            AND sb.`product_id` = si.`product_id`
            AND sb.`location_id` = si.`location_id`
            AND sb.`batch_no` = si.`batch_no`
            AND sb.`status` = 'ACTIVE'), 0);

-- z migrate_017_serials.sql
UPDATE `serial_numbers` sn
  JOIN `document_items` di ON TRIM(di.`serial_no`) = sn.`serial_no`
                          AND di.`product_id` = sn.`product_id`
  JOIN `documents` d ON d.`id` = di.`document_id`
                    AND d.`company_id` = sn.`company_id`
   SET sn.`status` = 'SHIPPED', sn.`location_id` = 0,
       sn.`out_document_id` = d.`id`, sn.`out_date` = d.`doc_date`,
       sn.`updated_at` = NOW()
 WHERE d.`status` = 'POSTED'
   AND d.`doc_type` IN ('VY','VD')
   AND ABS(di.`quantity` - 1) < 0.001
   AND sn.`status` = 'IN_STOCK'
   AND (sn.`in_date` IS NULL OR d.`doc_date` >= sn.`in_date`);

-- z migrate_021_revizia.sql
UPDATE `documents` d
  LEFT JOIN `orders` o ON o.id = d.order_id
   SET d.order_id = NULL
 WHERE d.order_id IS NOT NULL AND o.id IS NULL;

UPDATE `stock_blocks` sb
  JOIN `claims` c ON c.company_id = sb.company_id
                 AND sb.reason = CONCAT('Reklamácia ', c.number)
   SET sb.claim_id = c.id
 WHERE sb.claim_id IS NULL;

-- z migrate_022_roles_dedupe.sql
UPDATE user_companies uc
  JOIN roles d ON d.id = uc.role_id AND d.company_id IS NULL
  JOIN (SELECT code, MIN(id) AS keep_id FROM roles WHERE company_id IS NULL GROUP BY code) k ON k.code = d.code
   SET uc.role_id = k.keep_id
 WHERE d.id <> k.keep_id;

UPDATE roles r
  JOIN (SELECT code, MIN(id) AS keep_id, COUNT(*) AS n FROM roles WHERE company_id IS NULL GROUP BY code) k
    ON k.keep_id = r.id AND k.n > 1
   SET r.perms_version = r.perms_version + 1;

DELETE d FROM roles d
  JOIN (SELECT code, MIN(id) AS keep_id FROM roles WHERE company_id IS NULL GROUP BY code) k ON k.code = d.code
 WHERE d.company_id IS NULL AND d.id <> k.keep_id;


-- =====================================================================
--  5. UPRATANIE
-- =====================================================================
DROP PROCEDURE IF EXISTS `wms_add_column`;
DROP PROCEDURE IF EXISTS `wms_add_index`;
DROP PROCEDURE IF EXISTS `wms_add_fk`;
DROP PROCEDURE IF EXISTS `wms_set_column`;

SET FOREIGN_KEY_CHECKS = 1;

-- Keď sa niečo nepodarilo, vypíše sa to tu. Prázdny výpis = všetko
-- prebehlo. Systém funguje aj bez niektorého cudzieho kľúča; stráca sa
-- len kontrola väzby na strane databázy, kód si ju robí sám.
SELECT `co` AS `Nepodarilo sa`, `detail` AS `Čoho sa to týka`
  FROM `wms_install_log`;

SELECT 'WMS – databáza je pripravená.' AS `Hotovo`;
