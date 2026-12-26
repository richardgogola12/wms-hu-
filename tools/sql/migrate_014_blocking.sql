-- =====================================================================
-- MIGRÁCIA 014 – blokovaná zásoba a riadené zakladanie
--
-- Dve veci, ktoré skutočný sklad potrebuje a doteraz chýbali:
--
--   1. BLOKOVANÁ ZÁSOBA (karanténa)
--      Tovar fyzicky na sklade je, ale vydať sa nesmie: čaká na
--      reklamáciu, je poškodený, po záruke alebo ho pozastavila
--      kvalita. Doteraz sa to dalo riešiť len presunom na „odkladaciu"
--      lokáciu – nikde nebolo napísané prečo, kto a dokedy, a výdaj
--      tomu nič nebránilo.
--
--      Blokované množstvo sa drží na riadku zásoby (`blocked_quantity`),
--      dôvod a história v tabuľke `stock_blocks`. Voľná zásoba je potom
--      množstvo mínus rezervované mínus blokované.
--
--   2. RIADENÉ ZAKLADANIE
--      Pri príjme systém navrhne, kam tovar uložiť: najprv tam, kde už
--      je (aby nebol na piatich miestach), potom do jeho zóny, potom
--      kam sa zmestí. Karta si môže uložiť preferovanú lokáciu.
--
-- Migrácia je idempotentná – dá sa spustiť opakovane:
--   mysql -u root -p wms < install/migrate_014_blocking.sql
-- =====================================================================

DROP PROCEDURE IF EXISTS `wms14_add_column`;
DROP PROCEDURE IF EXISTS `wms14_add_index`;

DELIMITER $$
CREATE PROCEDURE `wms14_add_column`(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col)
  THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms14_add_index`(IN tbl VARCHAR(64), IN idx VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND INDEX_NAME = idx)
  THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$
DELIMITER ;

-- ---------------------------------------------------------------------
-- 1. BLOKOVANÉ MNOŽSTVO NA RIADKU ZÁSOBY
-- ---------------------------------------------------------------------
CALL wms14_add_column('stock_items', 'blocked_quantity',
  '`blocked_quantity` DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER `reserved_quantity`');

-- ---------------------------------------------------------------------
-- 2. DÔVODY A HISTÓRIA BLOKOVANIA
--
--    Riadok zostáva aj po uvoľnení – sklad musí vedieť ukázať, čo bolo
--    kedy zablokované a ako to skončilo. Preto sa nemaže, len mení stav.
-- ---------------------------------------------------------------------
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
  `document_id`  INT UNSIGNED     NULL DEFAULT NULL,   -- výdajka pri odpise
  `created_by`   INT UNSIGNED NOT NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_by`    INT UNSIGNED     NULL DEFAULT NULL,
  `closed_at`    DATETIME         NULL DEFAULT NULL,
  `close_note`   VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_sb_look` (`company_id`,`warehouse_id`,`product_id`,`status`),
  KEY `idx_sb_status` (`company_id`,`status`,`created_at`),
  CONSTRAINT `fk_sb_company` FOREIGN KEY (`company_id`) REFERENCES `companies`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sb_prod`    FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. RIADENÉ ZAKLADANIE
--
--    Stĺpec `products`.`default_location_id` v schéme už bol a nič ho
--    nepoužívalo. Odteraz je to miesto, kam tovar patrí – prvý návrh
--    pri zakladaní. Nie je to povinnosť: keď je lokácia plná, systém
--    ponúkne ďalšie. Pridáva sa k nemu len index.
-- ---------------------------------------------------------------------
CALL wms14_add_column('products', 'default_location_id',
  '`default_location_id` INT UNSIGNED NULL DEFAULT NULL AFTER `default_supplier_id`');
CALL wms14_add_index('products', 'idx_prod_defloc', 'KEY `idx_prod_defloc` (`default_location_id`)');

-- ---------------------------------------------------------------------
-- 4. NOVÉ PRÁVA
--
--    `stock.block`    – kto smie zásobu zablokovať a uvoľniť
--    `price.purchase` – kto smie vidieť nákupné ceny a obstarávaciu
--                       cenu zásob; skladník ich vidieť nemusí
-- ---------------------------------------------------------------------
INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'stock.block','Blokovanie zásoby (karanténa)','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'stock.block');

INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'price.purchase','Zobrazenie nákupných a obstarávacích cien','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'price.purchase');

-- Administrátor a vedúci skladu dostanú obe nové práva.
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` IN ('ADMIN','MANAZER')
   AND p.`code` IN ('stock.block','price.purchase')
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Role, ktoré doteraz nákupné ceny videli (mali plný prístup k číselníkom),
-- ich majú vidieť aj naďalej – nové právo nesmie nikomu nič zobrať.
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r
  JOIN `role_permissions` rp2 ON rp2.`role_id` = r.`id`
  JOIN `permissions` p2 ON p2.`id` = rp2.`permission_id` AND p2.`code` = 'product.edit'
  CROSS JOIN `permissions` p
 WHERE p.`code` = 'price.purchase'
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- ---------------------------------------------------------------------
-- 5. Dopočet blokovaného množstva z existujúcich záznamov
--    (pri prvom spustení nie je čo počítať, pri opakovanom to zarovná)
-- ---------------------------------------------------------------------
UPDATE `stock_items` si
   SET si.`blocked_quantity` = COALESCE((
         SELECT SUM(sb.`quantity`) FROM `stock_blocks` sb
          WHERE sb.`company_id` = si.`company_id`
            AND sb.`warehouse_id` = si.`warehouse_id`
            AND sb.`product_id` = si.`product_id`
            AND sb.`location_id` = si.`location_id`
            AND sb.`batch_no` = si.`batch_no`
            AND sb.`status` = 'ACTIVE'), 0);

DROP PROCEDURE IF EXISTS `wms14_add_column`;
DROP PROCEDURE IF EXISTS `wms14_add_index`;

-- Kontrola: musí vrátiť štyri riadky s hodnotou 1.
SELECT 'stock_items.blocked_quantity' AS co, COUNT(*) AS je FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_items' AND COLUMN_NAME = 'blocked_quantity'
UNION ALL
SELECT 'stock_blocks', COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_blocks'
UNION ALL
SELECT 'products.default_location_id', COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'default_location_id'
UNION ALL
SELECT 'pravo stock.block', COUNT(*) FROM `permissions` WHERE `code` = 'stock.block';
