-- =====================================================================
-- Migrácia 011 – rozšírenie na plnohodnotnú skladovú evidenciu
--
-- Prináša naraz základ pre: vlastné meny a kurzy, prepočet merných
-- jednotiek, cenové úrovne, odberateľské objednávky, ocenenie metódou
-- FIFO, súvisiace náklady, prílohy a komentáre, uložené zostavy,
-- kapacitu lokácií, cyklickú inventúru a vlnové vychystávanie.
--
-- Spustenie:
--   mysql -u root -p wms < install/migrate_011_erp.sql
--
-- Migrácia nemaže ani neprepisuje nič existujúce – iba pridáva.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 0. POMOCNÉ PROCEDÚRY
--
--    MySQL nevie `ADD COLUMN IF NOT EXISTS`. Keď jeden stĺpec v ALTER-e
--    už existuje, zlyhá celý príkaz a ostatné stĺpce sa nepridajú – a to
--    potichu, až kým niečo nespadne. Preto sa tu každý stĺpec pridáva
--    samostatne a len vtedy, keď naozaj chýba.
--
--    Vďaka tomu sa migrácia dá spustiť opakovane aj na databáze, kde
--    časť zmien už prebehla.
-- ---------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `wms_add_column`;
DROP PROCEDURE IF EXISTS `wms_add_index`;
DROP PROCEDURE IF EXISTS `wms_add_fk`;

DELIMITER $$

CREATE PROCEDURE `wms_add_column`(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col)
  THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms_add_index`(IN tbl VARCHAR(64), IN idx VARCHAR(64), IN cols TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND INDEX_NAME = idx)
  THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD KEY `', idx, '` (', cols, ')');
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms_add_fk`(IN tbl VARCHAR(64), IN fk VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND CONSTRAINT_NAME = fk)
  THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD CONSTRAINT `', fk, '` ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

DELIMITER ;

-- ---------------------------------------------------------------------
-- 1. MENY A KURZY
--    Číselník si napĺňa používateľ sám; systém dopredu nevie, s akými
--    menami firma pracuje. Domáca mena je práve jedna (is_home = 1) a
--    má kurz 1 – voči nej sa prepočítava všetko ostatné.
-- ---------------------------------------------------------------------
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

-- Kurzový lístok. Platí odo dňa `valid_from` do dňa, keď príde ďalší
-- záznam – preto sa nič nemaže a história ostáva dohľadateľná.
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

-- ---------------------------------------------------------------------
-- 2. PREPOČET MERNÝCH JEDNOTIEK
--    Karta sa eviduje v jednej jednotke (napr. ks), ale objednáva sa
--    v kartónoch a predáva v paletách. Tu je prevodný mostík: koľko
--    evidenčných jednotiek je v jednej cudzej.
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- 3. CENOVÉ ÚROVNE A CENOTVORBA
-- ---------------------------------------------------------------------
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

-- Konkrétna cena karty v danej úrovni. `valid_from`/`valid_to` robia
-- z toho zároveň termínované zľavy a akcie.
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

-- Partnerovi sa dá priradiť cenová úroveň a individuálna zľava.
CALL wms_add_column('partners', 'price_level_id', '`price_level_id` INT UNSIGNED NULL DEFAULT NULL AFTER `partner_type`');
CALL wms_add_column('partners', 'discount_pct', '`discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0 AFTER `price_level_id`');
CALL wms_add_column('partners', 'currency_id', '`currency_id` INT UNSIGNED NULL DEFAULT NULL AFTER `discount_pct`');
CALL wms_add_index('partners', 'idx_partner_plev', '`price_level_id`');
CALL wms_add_fk('partners', 'fk_partner_plev', 'FOREIGN KEY (`price_level_id`) REFERENCES `price_levels`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('partners', 'fk_partner_cur', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');
-- ---------------------------------------------------------------------
-- 4. ODBERATEĽSKÉ OBJEDNÁVKY
--    Doteraz boli objednávky len u dodávateľa. Stĺpec `order_type` ich
--    rozdelí a `reserved_quantity` drží, čo je na objednávku odložené.
-- ---------------------------------------------------------------------
CALL wms_add_column('orders', 'order_type', '`order_type` ENUM(''PURCHASE'',''SALES'') NOT NULL DEFAULT ''PURCHASE'' AFTER `company_id`');
CALL wms_add_column('orders', 'currency_id', '`currency_id` INT UNSIGNED NULL DEFAULT NULL AFTER `partner_id`');
CALL wms_add_column('orders', 'exchange_rate', '`exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `currency_id`');
CALL wms_add_column('orders', 'required_date', '`required_date` DATE NULL DEFAULT NULL AFTER `expected_date`');
CALL wms_add_column('orders', 'delivery_address', '`delivery_address` VARCHAR(200) NOT NULL DEFAULT '''' AFTER `reference`');
CALL wms_add_column('orders', 'confirmed_at', '`confirmed_at` DATETIME NULL DEFAULT NULL AFTER `required_date`');
CALL wms_add_index('orders', 'idx_ord_type', '`company_id`,`order_type`,`status`');
CALL wms_add_fk('orders', 'fk_ord_currency', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');
CALL wms_add_column('order_items', 'reserved_quantity', '`reserved_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `received_quantity`');
CALL wms_add_column('order_items', 'delivered_quantity', '`delivered_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `reserved_quantity`');
CALL wms_add_column('order_items', 'unit_id', '`unit_id` INT UNSIGNED NULL DEFAULT NULL AFTER `quantity`');
CALL wms_add_column('order_items', 'unit_factor', '`unit_factor` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `unit_id`');
CALL wms_add_column('order_items', 'discount_pct', '`discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_fk('order_items', 'fk_oi_unit', 'FOREIGN KEY (`unit_id`) REFERENCES `units`(`id`) ON DELETE SET NULL');
-- Výdajka vie, z ktorej odberateľskej objednávky vznikla.
CALL wms_add_column('documents', 'sales_order_id', '`sales_order_id` INT UNSIGNED NULL DEFAULT NULL AFTER `order_id`');
CALL wms_add_column('documents', 'currency_id', '`currency_id` INT UNSIGNED NULL DEFAULT NULL AFTER `partner_id`');
CALL wms_add_column('documents', 'exchange_rate', '`exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `currency_id`');
CALL wms_add_column('documents', 'wave_id', '`wave_id` INT UNSIGNED NULL DEFAULT NULL AFTER `sales_order_id`');
CALL wms_add_index('documents', 'idx_doc_so', '`sales_order_id`');
CALL wms_add_index('documents', 'idx_doc_wave', '`wave_id`');
CALL wms_add_fk('documents', 'fk_doc_so', 'FOREIGN KEY (`sales_order_id`) REFERENCES `orders`(`id`) ON DELETE SET NULL');
CALL wms_add_fk('documents', 'fk_doc_cur', 'FOREIGN KEY (`currency_id`) REFERENCES `currencies`(`id`) ON DELETE SET NULL');
CALL wms_add_column('document_items', 'unit_id', '`unit_id` INT UNSIGNED NULL DEFAULT NULL AFTER `quantity`');
CALL wms_add_column('document_items', 'unit_factor', '`unit_factor` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `unit_id`');
CALL wms_add_column('document_items', 'discount_pct', '`discount_pct` DECIMAL(6,3) NOT NULL DEFAULT 0 AFTER `unit_price`');
CALL wms_add_fk('document_items', 'fk_di_unit', 'FOREIGN KEY (`unit_id`) REFERENCES `units`(`id`) ON DELETE SET NULL');
-- ---------------------------------------------------------------------
-- 5. OCENENIE METÓDOU FIFO
--    Každý príjem založí vrstvu. Výdaj ju uberá od najstaršej. Keď je
--    firma nastavená na vážený priemer, vrstvy sa síce vedú tiež, ale
--    ocenenie výdaja sa z nich neberie – dajú sa teda kedykoľvek zapnúť.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stock_layers` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`   INT UNSIGNED NOT NULL,
  `warehouse_id` INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `batch_no`     VARCHAR(40)  NOT NULL DEFAULT '',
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
  CONSTRAINT `fk_layer_wh`      FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_layer_prod`    FOREIGN KEY (`product_id`)   REFERENCES `products`(`id`)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL wms_add_column('companies', 'valuation_method', '`valuation_method` ENUM(''AVG'',''FIFO'') NOT NULL DEFAULT ''AVG'' AFTER `currency`');
CALL wms_add_column('companies', 'home_currency_id', '`home_currency_id` INT UNSIGNED NULL DEFAULT NULL AFTER `valuation_method`');
-- ---------------------------------------------------------------------
-- 6. SÚVISIACE NÁKLADY
--    Doprava, clo, balné – rozpustia sa do skladovej ceny položiek
--    príjemky podľa hodnoty, množstva, hmotnosti alebo objemu.
-- ---------------------------------------------------------------------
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

CALL wms_add_column('document_items', 'landed_cost', '`landed_cost` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `discount_pct`');
-- ---------------------------------------------------------------------
-- 7. PRÍLOHY A KOMENTÁRE
--    Oboje je viazané na ľubovoľnú entitu – doklad, kartu, partnera,
--    objednávku – preto `entity` + `entity_id` namiesto cudzieho kľúča.
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- 8. ULOŽENÉ ZOSTAVY NA SERVERI
--    Doteraz žili len v prehliadači. Teraz sa dajú dať kolegovi alebo
--    nastaviť ako východzie pre celú firmu.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `saved_views` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `page`       VARCHAR(40)  NOT NULL,            -- routa obrazovky
  `grid_index` TINYINT      NOT NULL DEFAULT 0,
  `name`       VARCHAR(80)  NOT NULL,
  `config`     TEXT         NOT NULL,            -- JSON: stĺpce, triedenie, filtre
  `is_shared`  TINYINT(1)   NOT NULL DEFAULT 0,  -- vidia ju všetci vo firme
  `is_default` TINYINT(1)   NOT NULL DEFAULT 0,  -- nastaví sa po otvorení
  `owner_id`   INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sv_look` (`company_id`,`page`,`grid_index`),
  CONSTRAINT `fk_sv_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sv_owner`   FOREIGN KEY (`owner_id`)   REFERENCES `users`(`id`)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. KAPACITA LOKÁCIÍ
--    Stĺpce capacity/weight/volume v lokáciách už boli, ale nič ich
--    nestrážilo. Tu pribúda, čo sa má pri prekročení stať.
-- ---------------------------------------------------------------------
CALL wms_add_column('locations', 'max_weight_kg', '`max_weight_kg` DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER `capacity`');
CALL wms_add_column('locations', 'max_volume_m3', '`max_volume_m3` DECIMAL(12,4) NOT NULL DEFAULT 0 AFTER `max_weight_kg`');
CALL wms_add_column('locations', 'capacity_mode', '`capacity_mode` ENUM(''OFF'',''WARN'',''BLOCK'') NOT NULL DEFAULT ''OFF'' AFTER `max_volume_m3`');
CALL wms_add_column('locations', 'zone', '`zone` VARCHAR(20) NOT NULL DEFAULT '''' AFTER `capacity_mode`');
CALL wms_add_index('locations', 'idx_loc_zone', '`warehouse_id`,`zone`');
-- ---------------------------------------------------------------------
-- 10. CYKLICKÁ INVENTÚRA
--     Inventúra sa dá obmedziť na zónu, regál alebo skupinu kariet,
--     takže sa dá počítať priebežne namiesto raz ročne celý sklad.
-- ---------------------------------------------------------------------
CALL wms_add_column('inventories', 'scope', '`scope` ENUM(''FULL'',''ZONE'',''RACK'',''CATEGORY'',''ABC'') NOT NULL DEFAULT ''FULL'' AFTER `is_blind`');
CALL wms_add_column('inventories', 'scope_value', '`scope_value` VARCHAR(60) NOT NULL DEFAULT '''' AFTER `scope`');
CALL wms_add_column('inventories', 'cycle_days', '`cycle_days` INT NOT NULL DEFAULT 0 AFTER `scope_value`');
-- ---------------------------------------------------------------------
-- 11. VLNOVÉ VYCHYSTÁVANIE
--     Viac výdajok sa zlúči do jednej obchôdzky skladom.
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- 12. PALETY / SSCC
-- ---------------------------------------------------------------------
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
  `batch_no`   VARCHAR(40)  NOT NULL DEFAULT '',
  `quantity`   DECIMAL(15,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pi_pallet` (`pallet_id`),
  CONSTRAINT `fk_pi_pallet` FOREIGN KEY (`pallet_id`)  REFERENCES `pallets`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_pi_prod`   FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Prefix firmy pre generovanie EAN-13 a SSCC (GS1 prefix).
CALL wms_add_column('companies', 'gs1_prefix', '`gs1_prefix` VARCHAR(10) NOT NULL DEFAULT '''' AFTER `home_currency_id`');
CALL wms_add_column('companies', 'ean_counter', '`ean_counter` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `gs1_prefix`');
CALL wms_add_column('companies', 'sscc_counter', '`sscc_counter` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `ean_counter`');
-- ---------------------------------------------------------------------
-- 13. NOVÉ PRÁVA
-- ---------------------------------------------------------------------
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

-- Správca dostane všetko nové automaticky.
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

-- Role sa musia prekresliť, inak by práva nabehli až po odhlásení.
UPDATE `roles` SET `perms_version` = `perms_version` + 1;

-- ---------------------------------------------------------------------
-- 14. ZÁKLADNÁ NÁPLŇ – pre každú existujúcu firmu
--     Domáca mena a jedna cenová úroveň, aby systém po migrácii fungoval
--     aj bez toho, že by niekto niečo nastavoval.
-- ---------------------------------------------------------------------
INSERT IGNORE INTO `currencies` (`company_id`, `code`, `name`, `symbol`, `decimals`, `unit`, `is_home`, `sort_order`)
SELECT c.`id`, 'EUR', 'Euro', '€', 2, 1, 1, 1 FROM `companies` c;

UPDATE `companies` c
   SET c.`home_currency_id` = (SELECT x.`id` FROM `currencies` x
                                WHERE x.`company_id` = c.`id` AND x.`code` = 'EUR' LIMIT 1)
 WHERE c.`home_currency_id` IS NULL;

INSERT IGNORE INTO `price_levels` (`company_id`, `code`, `name`, `kind`, `value`, `is_default`, `sort_order`)
SELECT c.`id`, 'ZAKL', 'Základná predajná cena', 'FIXED', 0, 1, 1 FROM `companies` c;

-- ---------------------------------------------------------------------
-- Upratanie: pomocné procedúry už netreba.
-- ---------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `wms_add_column`;
DROP PROCEDURE IF EXISTS `wms_add_index`;
DROP PROCEDURE IF EXISTS `wms_add_fk`;
