-- =====================================================================
-- MIGRÁCIA 009 – presun materiálu medzi lokáciami v rámci skladu
-- Presun nie je doklad, ale priama operácia; v histórii má typ PL.
--     mysql -u root -p rga_wms < install/migrate_009_relocation.sql
-- =====================================================================
USE `rga_wms`;

ALTER TABLE `stock_movements`
  MODIFY COLUMN `doc_type` ENUM('PR','VY','PP','IP','IM','PL') NOT NULL;
