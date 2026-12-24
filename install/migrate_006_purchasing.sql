-- =====================================================================
-- MIGRÁCIA 006 – nákup a čiarové kódy
--   · hlavný dodávateľ na karte tovaru
--   · viac čiarových kódov na kartu (kartón, balenie, kód dodávateľa)
--   · cenník dodávateľov s históriou
--     mysql -u root -p wms_helios < install/migrate_006_purchasing.sql
-- =====================================================================
USE `wms_helios`;

ALTER TABLE `products`
  ADD COLUMN `default_supplier_id` INT UNSIGNED NULL DEFAULT NULL AFTER `max_stock`,
  ADD KEY `idx_prod_supplier` (`default_supplier_id`),
  ADD CONSTRAINT `fk_prod_supplier` FOREIGN KEY (`default_supplier_id`)
      REFERENCES `partners`(`id`) ON DELETE SET NULL;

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

-- existujúce EAN kódy sa prenesú do novej tabuľky ako hlavný kód
INSERT IGNORE INTO `product_barcodes` (`company_id`,`product_id`,`code`,`pack_qty`,`note`)
SELECT p.company_id, p.id, p.ean, 1, 'EAN z karty'
FROM `products` p WHERE p.ean IS NOT NULL AND p.ean <> '';
