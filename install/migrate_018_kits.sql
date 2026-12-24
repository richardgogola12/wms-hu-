-- =====================================================================
-- MIGRÁCIA 018 – montáž a rozobranie sád
--
-- Sada je karta, ktorá sa skladá z iných kariet – darčekové balenie,
-- zostava náradia, stroj s príslušenstvom. Na sklade existujú obe
-- podoby: komponenty aj hotová sada.
--
-- Bez tejto funkcie to sklad robí dvoma ručnými dokladmi a pri každej
-- montáži sa ručne prepisuje cena. Chyba v jednej položke znamená, že
-- zásoba aj ocenenie sú zle a nikto nevie prečo.
--
-- Spustenie (dá sa opakovane):
--   mysql -u root -p wms < install/migrate_018_kits.sql
-- =====================================================================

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

-- ---------------------------------------------------------------------
-- Právo na montáž
--
-- Montáž zakladá a realizuje výdajku aj príjemku, takže kto nesmie
-- jedno z toho, nesmie montovať. Toto právo je nad tým ako poistka –
-- montáž mení ocenenie zásob a nemá ju robiť každý.
-- ---------------------------------------------------------------------
INSERT INTO `permissions` (`code`,`name`,`module`)
SELECT 'kit.edit','Montáž a rozobranie sád','Sklad' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `code` = 'kit.edit');

INSERT INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.`id`, p.`id`
  FROM `roles` r CROSS JOIN `permissions` p
 WHERE r.`code` IN ('ADMIN','MANAZER')
   AND p.`code` = 'kit.edit'
   AND NOT EXISTS (SELECT 1 FROM `role_permissions` rp
                    WHERE rp.`role_id` = r.`id` AND rp.`permission_id` = p.`id`);

-- Kontrola: tri riadky s hodnotou 1.
SELECT 'tabulka product_components' AS co, COUNT(*) AS je FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_components'
UNION ALL
SELECT 'tabulka kit_operations', COUNT(*) FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kit_operations'
UNION ALL
SELECT 'pravo kit.edit', COUNT(*) FROM `permissions` WHERE `code` = 'kit.edit';
