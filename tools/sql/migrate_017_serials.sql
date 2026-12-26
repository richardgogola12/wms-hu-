-- =====================================================================
-- MIGRÁCIA 017 – sériové čísla naprieč systémom
--
-- Doteraz bolo sériové číslo jedno textové pole na riadku dokladu
-- (`document_items`.`serial_no`). To stačí na vytlačenie dodacieho
-- listu a na nič viac: riadok s desiatimi kusmi má desať sériových
-- čísel, nie jedno, a nikto sa nedozvie, kde ktorý kus je ani komu
-- odišiel. Pri reklamácii alebo záruke je to presne tá otázka, ktorú
-- treba vedieť zodpovedať.
--
-- Staré pole zostáva – číta z neho tlač dokladu aj terminál. Odteraz je
-- to len odvodený text; zdrojom pravdy je tabuľka čísel.
--
-- Spustenie (dá sa opakovane):
--   mysql -u root -p wms < install/migrate_017_serials.sql
-- =====================================================================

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

-- ---------------------------------------------------------------------
-- Prenesenie toho, čo už v starom poli je
--
-- Riadky realizovaných príjemiek s jedným sériovým číslom sa dajú
-- previesť automaticky: vieme tovar, sklad, lokáciu aj doklad. Riadky
-- s viacerými číslami v jednom poli sa neprenášajú – nedá sa určiť,
-- ktoré číslo patrí ktorému kusu, a vymyslené údaje sú horšie než
-- žiadne. Zostanú v starom poli ako text.
-- ---------------------------------------------------------------------
INSERT INTO `serial_numbers`
       (`company_id`,`product_id`,`serial_no`,`status`,`warehouse_id`,`location_id`,
        `batch_no`,`in_document_id`,`in_date`,`created_at`)
SELECT d.`company_id`, di.`product_id`, TRIM(di.`serial_no`), 'IN_STOCK',
       d.`warehouse_id`, di.`location_id`, di.`batch_no`, d.`id`, d.`doc_date`, NOW()
  FROM `document_items` di
  JOIN `documents` d ON d.`id` = di.`document_id`
  JOIN `products`  p ON p.`id` = di.`product_id`
 WHERE d.`status` = 'POSTED'
   AND d.`doc_type` IN ('PR','VO')
   AND di.`serial_no` IS NOT NULL
   AND TRIM(di.`serial_no`) <> ''
   AND di.`serial_no` NOT LIKE '%,%'
   AND di.`serial_no` NOT LIKE '% %'
   AND ABS(di.`quantity` - 1) < 0.001
   AND NOT EXISTS (SELECT 1 FROM `serial_numbers` sn
                    WHERE sn.`company_id` = d.`company_id`
                      AND sn.`product_id` = di.`product_id`
                      AND sn.`serial_no` = TRIM(di.`serial_no`));

-- Napojenie prenesených čísel na riadky, z ktorých prišli.
INSERT INTO `document_item_serials` (`document_id`,`document_item_id`,`serial_id`,`serial_no`)
SELECT di.`document_id`, di.`id`, sn.`id`, sn.`serial_no`
  FROM `document_items` di
  JOIN `documents` d ON d.`id` = di.`document_id`
  JOIN `serial_numbers` sn ON sn.`company_id` = d.`company_id`
                          AND sn.`product_id` = di.`product_id`
                          AND sn.`serial_no` = TRIM(di.`serial_no`)
 WHERE sn.`in_document_id` = d.`id`
   AND NOT EXISTS (SELECT 1 FROM `document_item_serials` dis
                    WHERE dis.`document_item_id` = di.`id`
                      AND dis.`serial_no` = sn.`serial_no`);

-- Kusy, ktoré už odišli jednokusovým výdajom, označíme ako odídené.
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

-- ---------------------------------------------------------------------
-- Právo na prehľad sériových čísel
-- ---------------------------------------------------------------------
INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'serial.view','Sériové čísla – vyhľadávanie','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'serial.view');

INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` IN ('ADMIN','MANAZER','SKLADNIK')
   AND p.`code` = 'serial.view'
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Kontrola: dva riadky s hodnotou 1 a potom počet prenesených čísel.
SELECT 'tabulka serial_numbers' AS co, COUNT(*) AS je FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'serial_numbers'
UNION ALL
SELECT 'tabulka document_item_serials', COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_item_serials'
UNION ALL
SELECT 'prenesenych cisel', COUNT(*) FROM `serial_numbers`;
