-- =====================================================================
-- MIGRÁCIA 019 – balenie, expedícia a prepravcovia
--
-- Výdajka hovorí, čo odišlo zo skladu. Nehovorí, čím to odišlo,
-- v koľkých balíkoch, koľko to vážilo a pod akým číslom to má odberateľ
-- sledovať. To je zásielka – a je to iná vec než doklad:
--
--   · jedna zásielka môže niesť viac výdajok (jeden odvoz),
--   · jedna výdajka sa môže rozpadnúť do viacerých zásielok,
--   · zásielka žije aj po realizácii dokladu – číslo od prepravcu
--     príde niekedy až na druhý deň.
--
-- Bez toho sklad odpovedá na „kde je moja objednávka" hľadaním
-- v e-mailoch.
--
-- Spustenie (dá sa opakovane):
--   mysql -u root -p wms < install/migrate_019_shipments.sql
-- =====================================================================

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

-- ---------------------------------------------------------------------
-- PRÁVA
-- ---------------------------------------------------------------------
INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'shipment.view','Expedícia – prehľad','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'shipment.view');

INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'shipment.edit','Expedícia – balenie a odosielanie','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'shipment.edit');

-- Expedíciu robí sklad, preto ju dostane aj skladník.
INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` IN ('ADMIN','MANAZER','SKLADNIK')
   AND p.`code` IN ('shipment.view','shipment.edit')
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Kontrola: tri riadky s hodnotou 1.
SELECT 'tabulka carriers' AS co, COUNT(*) AS je FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carriers'
UNION ALL
SELECT 'tabulka shipments', COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shipments'
UNION ALL
SELECT 'pravo shipment.edit', COUNT(*) FROM `permissions` WHERE `code` = 'shipment.edit';
