-- =====================================================================
-- MIGRÁCIA 005 – objednávky u dodávateľa
--     mysql -u root -p wms_helios < install/migrate_005_orders.sql
-- =====================================================================
USE `wms_helios`;

CREATE TABLE IF NOT EXISTS `orders` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`     INT UNSIGNED NOT NULL,
  `warehouse_id`   INT UNSIGNED NOT NULL,
  `partner_id`     INT UNSIGNED     NULL DEFAULT NULL,
  `number`         VARCHAR(30)  NOT NULL,
  `status`         ENUM('DRAFT','SENT','PARTIAL','COMPLETED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  `order_date`     DATE         NOT NULL,
  `expected_date`  DATE             NULL DEFAULT NULL,
  `reference`      VARCHAR(100) NOT NULL DEFAULT '',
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
  `unit_id`           INT UNSIGNED NOT NULL,
  `unit_price`        DECIMAL(15,4) NOT NULL DEFAULT 0,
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

ALTER TABLE `documents`
  ADD COLUMN `order_id` INT UNSIGNED NULL DEFAULT NULL AFTER `cancelled_at`;

-- nové práva a ich priradenie rolám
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
