-- =====================================================================
-- MIGRÁCIA 020 – komu je uložená zostava prístupná
--
-- Doteraz mala zostava len dva stavy: moja, alebo pre všetkých. Prax je
-- medzi tým: zostavu „Príjemky – nevybavené" chce vidieť dvojica ľudí
-- na príjme a nikto iný. Preto pribúda tretí stav – „vybraní ľudia" –
-- a tabuľka, ktorá tých ľudí drží.
--
--   is_shared = 0   len vlastník
--   is_shared = 1   všetci v spoločnosti
--   is_shared = 2   vlastník + ľudia v `saved_view_users`
--
-- Hodnoty 0 a 1 ostávajú, čo boli, takže existujúce zostavy sa správajú
-- presne ako predtým a nič sa nemusí prerábať.
--
-- Spustenie (dá sa opakovane):
--   mysql -u root -p wms < install/migrate_020_view_access.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS `saved_view_users` (
  `view_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`view_id`,`user_id`),
  KEY `idx_svu_user` (`user_id`),
  CONSTRAINT `fk_svu_view` FOREIGN KEY (`view_id`)
    REFERENCES `saved_views`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_svu_user` FOREIGN KEY (`user_id`)
    REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
