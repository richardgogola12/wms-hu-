-- =====================================================================
-- WMS  |  MySQL 8.0 / MariaDB 10.5+  |  schema.sql
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Databázu si vytvorte a vyberte vopred (názov je na vás, nastaví sa
-- v config.php); súbor sa spúšťa v nej:  mysql -u … -p NAZOV < wms.sql

DROP TABLE IF EXISTS `password_resets`;
DROP TABLE IF EXISTS `login_attempts`;
DROP TABLE IF EXISTS `user_warehouses`;
DROP TABLE IF EXISTS `supplier_prices`;
DROP TABLE IF EXISTS `product_barcodes`;
DROP TABLE IF EXISTS `order_items`;
DROP TABLE IF EXISTS `orders`;
DROP TABLE IF EXISTS `scan_tokens`;
DROP TABLE IF EXISTS `audit_log`;
DROP TABLE IF EXISTS `inventory_items`;
DROP TABLE IF EXISTS `inventories`;
DROP TABLE IF EXISTS `stock_movements`;
DROP TABLE IF EXISTS `stock_items`;
DROP TABLE IF EXISTS `document_items`;
DROP TABLE IF EXISTS `documents`;
DROP TABLE IF EXISTS `document_series`;
DROP TABLE IF EXISTS `products`;
DROP TABLE IF EXISTS `product_categories`;
DROP TABLE IF EXISTS `units`;
DROP TABLE IF EXISTS `partners`;
DROP TABLE IF EXISTS `locations`;
DROP TABLE IF EXISTS `warehouses`;
DROP TABLE IF EXISTS `user_companies`;
DROP TABLE IF EXISTS `role_permissions`;
DROP TABLE IF EXISTS `permissions`;
DROP TABLE IF EXISTS `roles`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `companies`;

-- ---------------------------------------------------------------------
-- 1. SPOLOČNOSTI (multi-company)
-- ---------------------------------------------------------------------
CREATE TABLE `companies` (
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

-- ---------------------------------------------------------------------
-- 2. POUŽÍVATELIA / ROLY / PRÁVA
-- ---------------------------------------------------------------------
CREATE TABLE `users` (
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

CREATE TABLE `roles` (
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

CREATE TABLE `permissions` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`        VARCHAR(60)  NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `module`      VARCHAR(40)  NOT NULL,
  `description` VARCHAR(255)     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `role_permissions` (
  `role_id`       INT UNSIGNED NOT NULL,
  `permission_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `idx_rp_perm` (`permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- väzba používateľ <-> spoločnosť (+ rola v danej spoločnosti)
CREATE TABLE `user_companies` (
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

-- ---------------------------------------------------------------------
-- 3. SKLADY A LOKÁCIE
-- ---------------------------------------------------------------------
CREATE TABLE `warehouses` (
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

CREATE TABLE `locations` (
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

-- ---------------------------------------------------------------------
-- 4. PARTNERI, MJ, KATEGÓRIE, TOVAR
-- ---------------------------------------------------------------------
CREATE TABLE `partners` (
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

CREATE TABLE `units` (
  `id`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`      VARCHAR(10) NOT NULL,
  `name`      VARCHAR(60) NOT NULL,
  `decimals`  TINYINT     NOT NULL DEFAULT 3,
  `is_active` TINYINT(1)  NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_units_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `product_categories` (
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

CREATE TABLE `products` (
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

-- ---------------------------------------------------------------------
-- 5. ČÍSELNÉ RADY A DOKLADY
--    doc_type: PR=Príjemka, VY=Výdajka, PP=Prevodka, IP=Inv.prebytok, IM=Inv.manko
-- ---------------------------------------------------------------------
CREATE TABLE `document_series` (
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

CREATE TABLE `documents` (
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

CREATE TABLE `document_items` (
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

-- ---------------------------------------------------------------------
-- 6. STAV SKLADU A POHYBY
-- ---------------------------------------------------------------------
CREATE TABLE `stock_items` (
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

CREATE TABLE `stock_movements` (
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

-- ---------------------------------------------------------------------
-- 7. INVENTÚRA
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- 5. OBNOVA ZABUDNUTÉHO HESLA
-- ---------------------------------------------------------------------
-- V databáze je uložený iba odtlačok tokenu, nikdy token samotný – kto by
-- sa dostal k databáze, nedokáže z nej heslo obnoviť. Token platí krátko
-- a dá sa použiť práve raz.
CREATE TABLE `password_resets` (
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

-- ---------------------------------------------------------------------
-- 5a. POKUSY O PRIHLÁSENIE
-- ---------------------------------------------------------------------
-- Blokovanie účtu nestačí – útočník môže skúšať rôzne mená z jednej adresy.
-- Preto sa sleduje aj počet neúspešných pokusov z jednej IP.
CREATE TABLE `login_attempts` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip_address` VARCHAR(45)  NOT NULL,
  `login`      VARCHAR(60)  NOT NULL DEFAULT '',
  `success`    TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_la_ip` (`ip_address`,`created_at`),
  KEY `idx_la_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5a. PRIHLÁSENÉ ZARIADENIA
-- ---------------------------------------------------------------------
-- Jeden riadok = jedno prihlásenie (prehliadač, terminál). Používateľ
-- ich vidí v profile a môže ich odhlásiť. V relácii je náhodný kľúč,
-- tu len jeho odtlačok – z tabuľky sa reláciou prihlásiť nedá.
-- Záznamy staršie ako 30 dní sa mažú samy (ochrana osobných údajov).
CREATE TABLE `user_sessions` (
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

-- ---------------------------------------------------------------------
-- 5c. SKENERY (zariadenia terminálu)
-- ---------------------------------------------------------------------
-- Každé zariadenie (aplikácia pre Android alebo prehliadač) má trvalý
-- identifikátor. Pri prvom použití na sklade sa zaregistruje; keď má sklad
-- nastavený limit (warehouses.max_scanners) a je plný, ďalšie zariadenie
-- sa nepustí. Správca môže zariadenie premenovať, zablokovať alebo
-- odstrániť (tým uvoľní miesto).
CREATE TABLE `scanner_devices` (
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

-- ---------------------------------------------------------------------
-- 5b. PRÍSTUP POUŽÍVATEĽA NA KONKRÉTNE SKLADY
-- ---------------------------------------------------------------------
-- Ak používateľ nemá v tejto tabuľke pre danú spoločnosť ani jeden riadok,
-- vidí všetky jej sklady (predvolené správanie). Len čo mu pridelíme
-- konkrétne sklady, obmedzí sa výhradne na ne.
CREATE TABLE `user_warehouses` (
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

-- ---------------------------------------------------------------------
-- 6b. ČIAROVÉ KÓDY A CENY DODÁVATEĽOV
-- ---------------------------------------------------------------------
-- Jeden tovar má bežne viac kódov: kód dodávateľa, kód vnútorného balenia
-- a kód kartónu. Stĺpec pack_qty hovorí, koľko MJ predstavuje jeden taký kód
-- (kartón = 12 ks), takže naskenovaním kartónu sa započíta rovno 12 kusov.
CREATE TABLE `product_barcodes` (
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

-- Cenník dodávateľov: každý dodávateľ má vlastnú cenu a tá sa v čase mení.
CREATE TABLE `supplier_prices` (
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

-- ---------------------------------------------------------------------
-- 7b. OBJEDNÁVKY U DODÁVATEĽA
-- ---------------------------------------------------------------------
CREATE TABLE `orders` (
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

CREATE TABLE `order_items` (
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

CREATE TABLE `inventories` (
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

CREATE TABLE `inventory_items` (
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

-- ---------------------------------------------------------------------
-- 8. AUDIT / HISTÓRIA
-- ---------------------------------------------------------------------
-- Tokeny skenov – ochrana pred dvojitým započítaním pri výpadku signálu.
-- Terminál pripája ku každému skenu jednorazový token; ak sa sken pošle
-- znova, server ho podľa tokenu rozpozná a nezapočíta druhýkrát.
-- Štatistika používania pre licenčný portál – len počty (src/usage.php)
CREATE TABLE `usage_counters` (
  `ckey` VARCHAR(40)     NOT NULL,
  `n`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`ckey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `scan_tokens` (
  `token`      CHAR(16)     NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token`),
  KEY `idx_st_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_slovak_ci;

CREATE TABLE `audit_log` (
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

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- ROZŠÍRENIE 011 – meny, jednotky, cenotvorba, FIFO, prílohy, palety
-- =====================================================================

CREATE TABLE `currencies` (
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

CREATE TABLE `exchange_rates` (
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

CREATE TABLE `unit_conversions` (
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

CREATE TABLE `price_levels` (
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

CREATE TABLE `product_prices` (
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

CREATE TABLE `stock_layers` (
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

CREATE TABLE `landed_costs` (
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

CREATE TABLE `attachments` (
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

CREATE TABLE `comments` (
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

-- Nastavenia používateľa: zobrazenie mriežok, zvolený sklad a podobné
-- veci, ktoré musia prežiť prechod na iný počítač a byť v zálohe.
-- Nastavenia celej inštalácie: názov a logo systému, licencia, identita
-- inštalácie. Nie sú v config.php, aby prešli zálohou a aktualizácia ich
-- neprepísala.
CREATE TABLE `system_settings` (
  `skey`       VARCHAR(80)  NOT NULL,
  `svalue`     MEDIUMTEXT   NOT NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_settings` (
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

CREATE TABLE `saved_views` (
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

-- Komu je zostava prístupná, keď `is_shared` = 2. Vlastník tu byť nemusí,
-- svoju zostavu vidí vždy.
CREATE TABLE `saved_view_users` (
  `view_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`view_id`,`user_id`),
  KEY `idx_svu_user` (`user_id`),
  CONSTRAINT `fk_svu_view` FOREIGN KEY (`view_id`) REFERENCES `saved_views`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_svu_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- BLOKOVANÁ ZÁSOBA (karanténa)
--
-- Tovar je fyzicky na sklade, ale vydať sa nesmie. Riadok tu zostáva aj
-- po uvoľnení – sklad musí vedieť ukázať, čo bolo kedy zablokované,
-- kto to urobil a ako to skončilo.
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- CHYBY APLIKÁCIE
--
-- Rovnaká chyba na rovnakom mieste je jeden riadok s počítadlom –
-- inak by jedna chyba v cykle zaplnila tabuľku a to podstatné by sa
-- v nej stratilo. Tabuľka je spoločná pre všetky spoločnosti, lebo
-- chyba kódu nepatrí žiadnej z nich.
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- REKLAMÁCIE A VRATKY
--
-- Reklamácia nie je doklad, je to prípad, ktorý trvá: tovar príde,
-- leží v karanténe, niekto ho posúdi a až potom sa rozhodne. Doklady
-- (vratka od odberateľa, vratka dodávateľovi, odpis) sa na ňu vešajú
-- cez `documents`.`claim_id`.
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- SÉRIOVÉ ČÍSLA
--
-- Každý kus má vlastný záznam, ktorý vie, kde je a kam sa pohyboval.
-- Jedno textové pole na riadku dokladu na to nestačí: riadok s desiatimi
-- kusmi má desať čísel, nie jedno, a pri reklamácii treba vedieť, komu
-- konkrétny kus odišiel.
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- ZLOŽENIE SÁD
--
-- Sada je karta, ktorá sa skladá z iných kariet. Na sklade existujú obe
-- podoby – komponenty aj hotová sada – a medzi nimi sa prechádza
-- montážou a rozobraním.
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- PREPRAVCOVIA
--
-- Vzor adresy na sledovanie má `{t}` namiesto čísla zásielky, takže
-- kvôli novému prepravcovi netreba meniť kód.
-- ---------------------------------------------------------------------
CREATE TABLE `carriers` (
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

-- ---------------------------------------------------------------------
-- ZÁSIELKY (balenie a expedícia)
--
-- Výdajka hovorí, čo odišlo zo skladu. Zásielka hovorí, čím to odišlo,
-- v koľkých balíkoch a pod akým číslom to odberateľ sleduje. Jedna
-- zásielka môže niesť viac výdajok a žije aj po realizácii dokladu –
-- číslo od prepravcu príde niekedy až na druhý deň.
-- ---------------------------------------------------------------------
CREATE TABLE `shipments` (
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

CREATE TABLE `shipment_documents` (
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

CREATE TABLE `product_components` (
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

-- História montáží. Drží oba doklady pohromade, aby bolo vidieť, že
-- výdajka komponentov a príjemka sady patria k jednej operácii.
CREATE TABLE `kit_operations` (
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

CREATE TABLE `serial_numbers` (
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

-- Napojenie čísel na riadky dokladov. `serial_no` je tu zámerne aj ako
-- text: doklad musí zostať čitateľný aj keby záznam čísla zanikol.
CREATE TABLE `document_item_serials` (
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

CREATE TABLE `claims` (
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

CREATE TABLE `claim_items` (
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

CREATE TABLE `app_errors` (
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

CREATE TABLE `stock_blocks` (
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

CREATE TABLE `pick_waves` (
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

CREATE TABLE `pallets` (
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

CREATE TABLE `pallet_items` (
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
-- ZÁKLADNÉ ČÍSELNÍKY
-- =====================================================================
INSERT INTO `units` (`code`,`name`,`decimals`) VALUES
('ks','Kus',0),('bal','Balenie',0),('pal','Paleta',0),('kg','Kilogram',3),
('g','Gram',3),('l','Liter',3),('m','Meter',3),('m2','Meter štvorcový',3),
('m3','Meter kubický',3),('hod','Hodina',2);

INSERT INTO `permissions` (`code`,`name`,`module`) VALUES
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

-- Systémové role (company_id = NULL). Jedinečný kľúč NULL nestráži,
-- preto sa vkladajú len tie, ktoré ešte nie sú – inak by každá
-- aktualizácia databázy pridala štyri role znova.
INSERT INTO `roles` (`company_id`,`code`,`name`,`description`,`is_system`)
SELECT NULL, v.code, v.name, v.descr, 1 FROM (
  SELECT 'ADMIN' AS code, 'Administrátor' AS name, 'Plný prístup ku všetkým funkciám' AS descr
  UNION ALL SELECT 'MANAZER', 'Vedúci skladu', 'Doklady, inventúra, prehľady, číselníky'
  UNION ALL SELECT 'SKLADNIK', 'Skladník', 'Príjem, výdaj, inventúrny zápis'
  UNION ALL SELECT 'CITATEL', 'Čitateľ', 'Iba čítanie'
) v
WHERE NOT EXISTS (SELECT 1 FROM `roles` x WHERE x.company_id IS NULL AND x.code = v.code);

-- ADMIN = všetky práva
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p WHERE r.code='ADMIN' AND r.company_id IS NULL;

-- MANAZER = všetko okrem admin.*
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code='MANAZER' AND r.company_id IS NULL
  -- predvolené práva len pre novú rolu; úpravy správcu aktualizácia neprepíše
  AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.role_id = r.id)
  AND p.module <> 'Správa';

-- SKLADNIK
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code='SKLADNIK' AND r.company_id IS NULL
  -- predvolené práva len pre novú rolu; úpravy správcu aktualizácia neprepíše
  AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.role_id = r.id)
  AND p.code IN (
 'dashboard.view','product.view','partner.view','warehouse.view',
 'doc.in.view','doc.in.edit','doc.in.post','doc.out.view','doc.out.edit','doc.out.post',
 'doc.transfer.view','doc.transfer.edit','doc.transfer.post','doc.multiply',
 'stock.view','movement.view','inventory.view','inventory.edit','report.view','order.view');

-- CITATEL
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p
WHERE r.code='CITATEL' AND r.company_id IS NULL
  -- predvolené práva len pre novú rolu; úpravy správcu aktualizácia neprepíše
  AND NOT EXISTS (SELECT 1 FROM `role_permissions` x WHERE x.role_id = r.id)
  AND p.code IN (
 'dashboard.view','product.view','partner.view','warehouse.view','doc.in.view',
 'doc.out.view','doc.transfer.view','stock.view','movement.view','inventory.view','report.view','order.view');
