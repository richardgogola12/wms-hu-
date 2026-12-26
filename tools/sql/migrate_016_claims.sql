-- =====================================================================
-- MIGRÁCIA 016 – reklamácie a vratky
--
-- Reklamácia nie je doklad, je to prípad, ktorý trvá: tovar príde,
-- leží v karanténe, niekto ho posúdi a až potom sa rozhodne, čo s ním.
-- Doklady, ktoré k nej vznikajú, sa na ňu vešajú cez
-- `documents`.`claim_id`.
--
-- Pribúdajú aj dva typy dokladov:
--   VO – vratka od odberateľa (tovar prichádza na sklad)
--   VD – vratka dodávateľovi (tovar odchádza zo skladu)
--
-- Obe sa pridávajú do zoznamu povolených hodnôt stĺpca doc_type v
-- troch tabuľkách. Bez toho by zápis skončil chybou alebo by sa uložil
-- prázdny typ a doklad by zmizol zo všetkých zoznamov.
--
-- Spustenie (dá sa opakovane):
--   mysql -u root -p wms < install/migrate_016_claims.sql
-- =====================================================================

DROP PROCEDURE IF EXISTS `wms16_add_column`;
DELIMITER $$
CREATE PROCEDURE `wms16_add_column`(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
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
-- 1. NOVÉ TYPY DOKLADOV
-- ---------------------------------------------------------------------
ALTER TABLE `documents`
  MODIFY COLUMN `doc_type` ENUM('PR','VY','PP','VO','VD','IP','IM') NOT NULL;

ALTER TABLE `document_series`
  MODIFY COLUMN `doc_type` ENUM('PR','VY','PP','VO','VD','IP','IM') NOT NULL;

ALTER TABLE `stock_movements`
  MODIFY COLUMN `doc_type` ENUM('PR','VY','PP','VO','VD','IP','IM','PL') NOT NULL;

-- ---------------------------------------------------------------------
-- 2. REKLAMÁCIE
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `claims` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `number`         VARCHAR(20)  NOT NULL,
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
  `ext_number`     VARCHAR(40)  NOT NULL DEFAULT '',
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
  `defect`      VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_ci_claim` (`claim_id`),
  CONSTRAINT `fk_ci_claim` FOREIGN KEY (`claim_id`) REFERENCES `claims`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ci_prod`  FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL wms16_add_column('documents', 'claim_id',
  '`claim_id` INT UNSIGNED NULL DEFAULT NULL AFTER `wave_id`');

-- ---------------------------------------------------------------------
-- 3. PRÁVA A ČÍSELNÉ RADY
-- ---------------------------------------------------------------------
INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'claim.view','Reklamácie – prehľad','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'claim.view');

INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'claim.edit','Reklamácie – zakladanie a vybavenie','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'claim.edit');

-- Nové typy dokladov nepotrebujú nové práva: vratka od odberateľa je
-- príjem (doc.in.*) a vratka dodávateľovi je výdaj (doc.out.*). Kto
-- smie príjemky, smie aj vratky od odberateľov – je to tá istá práca,
-- len opačným smerom.

INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` IN ('ADMIN','MANAZER')
   AND p.`code` IN ('claim.view','claim.edit')
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Skladník reklamácie vidí a zakladá – tovar prijíma on.
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` = 'SKLADNIK' AND p.`code` IN ('claim.view','claim.edit')
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Číselné rady pre nové typy dokladov pre každú existujúcu spoločnosť.
INSERT INTO `document_series`
       (`company_id`,`doc_type`,`code`,`name`,`prefix`,`year_part`,
        `number_length`,`next_number`,`is_default`,`is_active`)
SELECT c.`id`, 'VO', CONCAT('VO', YEAR(CURDATE())),
       CONCAT('Vratky od odberateľov ', YEAR(CURDATE())), 'VO', YEAR(CURDATE()),
       5, 1, 1, 1
  FROM `companies` c
 WHERE NOT EXISTS (SELECT 1 FROM `document_series` s
                    WHERE s.`company_id` = c.`id` AND s.`doc_type` = 'VO');

INSERT INTO `document_series`
       (`company_id`,`doc_type`,`code`,`name`,`prefix`,`year_part`,
        `number_length`,`next_number`,`is_default`,`is_active`)
SELECT c.`id`, 'VD', CONCAT('VD', YEAR(CURDATE())),
       CONCAT('Vratky dodávateľom ', YEAR(CURDATE())), 'VD', YEAR(CURDATE()),
       5, 1, 1, 1
  FROM `companies` c
 WHERE NOT EXISTS (SELECT 1 FROM `document_series` s
                    WHERE s.`company_id` = c.`id` AND s.`doc_type` = 'VD');

DROP PROCEDURE IF EXISTS `wms16_add_column`;

-- Kontrola: musí vrátiť päť riadkov s hodnotou 1.
SELECT 'documents.doc_type pozna VO' AS co, COUNT(*) AS je
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'
   AND COLUMN_NAME = 'doc_type' AND COLUMN_TYPE LIKE '%VO%'
UNION ALL
SELECT 'stock_movements.doc_type pozna VD', COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements'
   AND COLUMN_NAME = 'doc_type' AND COLUMN_TYPE LIKE '%VD%'
UNION ALL
SELECT 'tabulka claims', COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'claims'
UNION ALL
SELECT 'documents.claim_id', COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents' AND COLUMN_NAME = 'claim_id'
UNION ALL
SELECT 'pravo claim.edit', COUNT(*) FROM `permissions` WHERE `code` = 'claim.edit';
