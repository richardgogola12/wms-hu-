-- =====================================================================
-- MIGRÁCIA 013 – stav „potvrdená" pre odberateľskú objednávku
--
-- Odberateľská objednávka má o jeden stav viac než dodávateľská:
-- po potvrdení je tovar odložený (rezervovaný), ale ešte nič neodišlo.
-- Tento stav sa volá CONFIRMED a v zozname povolených hodnôt stĺpca
-- `orders`.`status` chýbal.
--
-- Čo to spôsobovalo: potvrdenie objednávky zapisovalo hodnotu, ktorú
-- stĺpec nepozná. V striktnom režime MySQL to skončilo chybou a tovar
-- zostal nerezervovaný; bez striktného režimu sa uložil prázdny stav
-- a objednávka zmizla zo všetkých zoznamov – rezervácia pritom držala
-- zásobu a nikto nevedel prečo.
--
-- Migrácia len rozširuje zoznam hodnôt, takže sa dá spustiť opakovane
-- a existujúce objednávky sa jej nedotknú:
--   mysql -u root -p wms < install/migrate_013_order_status.sql
-- =====================================================================

ALTER TABLE `orders`
  MODIFY COLUMN `status`
    ENUM('DRAFT','SENT','CONFIRMED','PARTIAL','COMPLETED','CANCELLED')
    NOT NULL DEFAULT 'DRAFT';

-- ---------------------------------------------------------------------
-- Náprava objednávok, ktoré sa potvrdiť pokúsili a prišli o stav.
--
-- Prázdny stav mohol vzniknúť len takto. Rezervácie v riadkoch hovoria,
-- že potvrdenie prebehlo, takže sa im stav vráti; zvyšok ide do
-- rozpracovaných, aby sa dali potvrdiť znova.
-- ---------------------------------------------------------------------
UPDATE `orders` o
   SET o.`status` = 'CONFIRMED'
 WHERE o.`status` = ''
   AND o.`order_type` = 'SALES'
   AND EXISTS (SELECT 1 FROM `order_items` oi
                WHERE oi.`order_id` = o.`id` AND oi.`reserved_quantity` > 0);

UPDATE `orders`
   SET `status` = 'DRAFT'
 WHERE `status` = '';

-- Kontrola: musí vrátiť 1 a potom 0.
SELECT 'orders.status pozná CONFIRMED' AS co, COUNT(*) AS je
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders'
   AND COLUMN_NAME = 'status' AND COLUMN_TYPE LIKE '%CONFIRMED%'
UNION ALL
SELECT 'objednávky bez stavu', COUNT(*) FROM `orders` WHERE `status` = '';
