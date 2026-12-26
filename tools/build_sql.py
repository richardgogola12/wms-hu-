#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Zostaví JEDEN inštalačný súbor `install/wms.sql`.

Prečo to nie je len zlepených dvadsať migrácií: tie sa dajú spustiť len
v poradí a len raz, a `schema.sql` sa od nich postupne rozišiel – časť
cudzích kľúčov existovala iba v migráciách, takže čerstvá inštalácia
mala inú databázu než aktualizovaná.

Tu je jediný zdroj pravdy `tools/sql/schema.sql`. Z neho sa vygeneruje
súbor, ktorý:

  * na prázdnej databáze vytvorí všetko naraz,
  * na existujúcej dorovná, čo chýba – stĺpce, indexy, cudzie kľúče aj
    zmenené typy (napr. nové hodnoty v ENUM),
  * dá sa spustiť koľkokrát chce, zakaždým s rovnakým výsledkom.

Dátové kroky zo starých migrácií (dopočty a číselníky) sa pripoja na
koniec; sú písané ako `INSERT IGNORE` alebo ako dopočet nad prázdnou
množinou, takže na novej databáze neurobia nič.

Spustenie:  python3 tools/build_sql.py
"""

import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SCHEMA = os.path.join(ROOT, 'tools', 'sql', 'schema.sql')
OUT = os.path.join(ROOT, 'install', 'wms.sql')

# riadok definície stĺpca:  `kod` TYP ...
COL = re.compile(r'^\s*`([a-z0-9_]+)`\s+(.+?),?\s*$', re.I)
KEY = re.compile(r'^\s*(UNIQUE\s+)?KEY\s+`([a-z0-9_]+)`\s*\((.+?)\),?\s*$', re.I)
FK = re.compile(r'^\s*CONSTRAINT\s+`([a-z0-9_]+)`\s+(FOREIGN KEY.+?),?\s*$', re.I)
PK = re.compile(r'^\s*PRIMARY KEY', re.I)


def tabulky(sql):
    """Rozoberie schema.sql na tabuľky a ich časti."""
    out = []
    for m in re.finditer(r'CREATE TABLE `([a-z0-9_]+)` \((.*?)\n\) ENGINE[^;]*;', sql, re.S):
        meno, telo = m.group(1), m.group(2)
        stlpce, kluce, fky = [], [], []
        predchadzajuci = None
        for riadok in telo.split('\n'):
            holy = riadok.split('--')[0].rstrip()
            if not holy.strip():
                continue
            if PK.match(holy):
                continue
            mk = KEY.match(holy)
            if mk:
                kluce.append((mk.group(2), mk.group(3).strip(),
                              bool(mk.group(1))))
                continue
            mf = FK.match(holy)
            if mf:
                fky.append((mf.group(1), mf.group(2).strip()))
                continue
            mc = COL.match(holy)
            if mc and not holy.lstrip().upper().startswith(('KEY', 'UNIQUE', 'CONSTRAINT', 'PRIMARY')):
                stlpce.append((mc.group(1), mc.group(2).strip(), predchadzajuci))
                predchadzajuci = mc.group(1)
        out.append({'meno': meno, 'create': m.group(0),
                    'stlpce': stlpce, 'kluce': kluce, 'fky': fky})
    return out


def sql_literal(s):
    return "'" + s.replace('\\', '\\\\').replace("'", "''") + "'"


PROCEDURY = """
-- ---------------------------------------------------------------------
-- POMOCNÉ PROCEDÚRY
--
-- MySQL nevie `ADD COLUMN IF NOT EXISTS`. Keď jeden stĺpec v ALTER-e už
-- existuje, zlyhá celý príkaz a zvyšok sa nepridá – a to potichu. Preto
-- sa každá zmena pýta `information_schema`, či ju vôbec treba.
-- ---------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `wms_add_column`;
DROP PROCEDURE IF EXISTS `wms_add_index`;
DROP PROCEDURE IF EXISTS `wms_add_fk`;
DROP PROCEDURE IF EXISTS `wms_set_column`;

-- Sem sa zapíše, čo sa nepodarilo. Na konci sa to vypíše a tabuľka
-- zmizne – nezostáva po nej v databáze nič.
--
-- Zámerne NIE dočasná: phpMyAdmin vie veľký súbor spracovať po častiach
-- a dočasná tabuľka by medzitým zanikla aj s procedúrami, ktoré do nej
-- zapisujú.
CREATE TABLE IF NOT EXISTS `wms_install_log` (
  `co`     VARCHAR(40)  NOT NULL,
  `detail` VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
TRUNCATE TABLE `wms_install_log`;

DELIMITER $$

CREATE PROCEDURE `wms_add_column`(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl
                    AND COLUMN_NAME = col) THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms_add_index`(IN tbl VARCHAR(64), IN idx VARCHAR(64), IN ddl TEXT)
BEGIN
  -- Index je o rýchlosť, nie o správnosť – keď sa nepodarí (napr. keď
  -- hosting obmedzuje dĺžku kľúča), zapíše sa to a pokračuje sa.
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION
  BEGIN
    INSERT INTO `wms_install_log` (`co`, `detail`)
    VALUES ('index', CONCAT(tbl, '.', idx));
  END;

  IF EXISTS (SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl)
     AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl
                        AND INDEX_NAME = idx) THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

CREATE PROCEDURE `wms_add_fk`(IN tbl VARCHAR(64), IN fk VARCHAR(64), IN ddl TEXT)
BEGIN
  -- Meno cudzieho kľúča je v InnoDB jedinečné v rámci CELEJ databázy,
  -- nie iba tabuľky. Keď sa hľadalo len v tabuľke, kľúč založený
  -- staršou verziou sa nenašiel, pridal sa druhýkrát a MySQL to odmietlo
  -- hláškou 1823 „Failed to add the foreign key constraint to system
  -- tables". Preto sa pozerá do REFERENTIAL_CONSTRAINTS podľa mena.
  --
  -- Keby to aj tak zlyhalo (na zdieľanom hostingu sa stáva, že kľúč
  -- zostane v dátovom slovníku po neúspešnom pokuse), zapíše sa to a
  -- pokračuje sa ďalej. Prerušiť kvôli jednému kľúču celú inštaláciu by
  -- bolo horšie než ho nemať – zoznam neúspešných sa vypíše na konci.
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION
  BEGIN
    INSERT INTO `wms_install_log` (`co`, `detail`)
    VALUES ('cudzí kľúč', CONCAT(tbl, '.', fk));
  END;

  IF EXISTS (SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl)
     AND NOT EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
                      WHERE CONSTRAINT_SCHEMA = DATABASE()
                        AND CONSTRAINT_NAME = fk)
     AND NOT EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                      WHERE TABLE_SCHEMA = DATABASE()
                        AND CONSTRAINT_NAME = fk
                        AND CONSTRAINT_TYPE = 'FOREIGN KEY') THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD CONSTRAINT `', fk, '` ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

-- Zrovná typ stĺpca, keď sa líši. Používa sa hlavne na ENUM-y, do
-- ktorých časom pribudli hodnoty: `document_items.doc_type`, stavy
-- dokladov a podobne. Keď typ sedí, neurobí nič – prestavba tabuľky
-- na veľkej databáze trvá a nemá sa robiť zbytočne.
CREATE PROCEDURE `wms_set_column`(IN tbl VARCHAR(64), IN col VARCHAR(64),
                                  IN want TEXT, IN ddl TEXT)
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl
                AND COLUMN_NAME = col
                AND LOWER(REPLACE(COLUMN_TYPE,' ','')) <> LOWER(REPLACE(want,' ',''))) THEN
    SET @s = CONCAT('ALTER TABLE `', tbl, '` MODIFY COLUMN `', col, '` ', ddl);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END$$

DELIMITER ;
"""


def main():
    sql = open(SCHEMA, encoding='utf-8').read()
    tabs = tabulky(sql)
    if not tabs:
        print('CHYBA: v schéme sa nenašla ani jedna tabuľka')
        return 2

    hlava = sql[:sql.index('CREATE TABLE')]
    # `schema.sql` začína blokom DROP TABLE – pri čistej inštalácii je to
    # v poriadku, ale tento súbor má bežať aj nad ostrou databázou, kde
    # by zmazal úplne všetko. Preto von s ním.
    hlava = re.sub(r'^DROP TABLE .*?;\s*$', '', hlava, flags=re.M)
    hlava = re.sub(r'\n{3,}', '\n\n', hlava)
    # dáta zo schémy (číselníky, prvá spoločnosť, práva)
    data_schema = re.findall(r'^INSERT INTO .*?;\s*$', sql, re.S | re.M)

    von = []
    von.append("""-- =====================================================================
--  WMS – jediný inštalačný súbor
--
--  Najjednoduchšie: webový inštalátor  https://vas-server/wms/install.php
--  (databázu len vytvorte prázdnu, inštalátor tento súbor spustí sám).
--
--  Ručne:  mysql -u POUZIVATEL -p NAZOV_DATABAZY < install/wms.sql
--          alebo phpMyAdmin → vybrať databázu → Import → tento súbor
--
--  Na prázdnej databáze vytvorí všetky tabuľky a základné údaje. Na existujúcej
--  databáze dorovná, čo chýba – stĺpce, indexy, cudzie kľúče aj zmenené
--  typy. Dá sa spustiť opakovane; druhé spustenie neurobí nič.
--
--  TENTO SÚBOR SA NEUPRAVUJE RUČNE. Generuje ho `tools/build_sql.py`
--  z `tools/sql/schema.sql`, ktorý je jediným zdrojom pravdy. Keby sa
--  upravoval tu, obe podoby databázy by sa opäť rozišli – presne to
--  sa stalo starým migráciám.
-- =====================================================================
""")
    von.append(hlava.strip() + '\n')
    von.append(PROCEDURY)

    von.append("""
-- =====================================================================
--  1. TABUĽKY
--     Na prázdnej databáze sa vytvoria tu a celý oddiel 2 je potom
--     zbytočný. Na existujúcej sa preskočia a dorovná ich oddiel 2.
-- =====================================================================
""")
    for t in tabs:
        von.append(t['create'].replace('CREATE TABLE `', 'CREATE TABLE IF NOT EXISTS `', 1))
        von.append('')

    von.append("""
-- =====================================================================
--  2. DOROVNANIE EXISTUJÚCEJ DATABÁZY
--     Každý stĺpec, index a cudzí kľúč zo schémy. Čo už je na mieste,
--     sa preskočí.
-- =====================================================================
""")
    for t in tabs:
        riadky = []
        for col, ddl, po in t['stlpce']:
            miesto = (' AFTER `%s`' % po) if po else ' FIRST'
            riadky.append("CALL wms_add_column(%s, %s, %s);" % (
                sql_literal(t['meno']), sql_literal(col),
                sql_literal('`%s` %s%s' % (col, ddl, miesto))))
            # Zrovnávať typ má zmysel tam, kde sa mení: do ENUM-ov
            # pribúdajú hodnoty, VARCHAR-y sa predlžujú. Čísla a dátumy
            # sa nemenia a prestavba tabuľky kvôli nim by bola zbytočná.
            mt = re.match(r"((?:ENUM\s*\([^)]*\))|(?:VARCHAR\s*\(\d+\)))", ddl, re.I)
            if mt and 'AUTO_INCREMENT' not in ddl.upper():
                riadky.append("CALL wms_set_column(%s, %s, %s, %s);" % (
                    sql_literal(t['meno']), sql_literal(col),
                    sql_literal(mt.group(1)), sql_literal(ddl)))
        for idx, cols, uniq in t['kluce']:
            riadky.append("CALL wms_add_index(%s, %s, %s);" % (
                sql_literal(t['meno']), sql_literal(idx),
                sql_literal('%sKEY `%s` (%s)' % ('UNIQUE ' if uniq else '', idx, cols))))
        for fk, ddl in t['fky']:
            riadky.append("CALL wms_add_fk(%s, %s, %s);" % (
                sql_literal(t['meno']), sql_literal(fk), sql_literal(ddl)))
        if riadky:
            von.append('-- ' + t['meno'])
            von.extend(riadky)
            von.append('')

    von.append("""
-- =====================================================================
--  3. ZÁKLADNÉ ÚDAJE
--     Číselníky, práva a prvá spoločnosť. Všetko cez INSERT IGNORE,
--     takže na existujúcej databáze sa nič neprepíše.
-- =====================================================================
""")
    for ins in data_schema:
        von.append(ins.replace('INSERT INTO', 'INSERT IGNORE INTO', 1).strip())
        von.append('')

    # dátové kroky zo starých migrácií
    migr = []
    for f in sorted(os.listdir(os.path.dirname(SCHEMA))):
        if not f.startswith('migrate_') or not f.endswith('.sql'):
            continue
        txt = open(os.path.join(os.path.dirname(SCHEMA), f), encoding='utf-8').read()
        # DELETE d FROM … – len cielené čistenie (zdvojené systémové role)
        for st in re.findall(r'^(?:INSERT IGNORE INTO|UPDATE|DELETE \w+ FROM)\s.*?;\s*$', txt, re.S | re.M):
            if 'wms_add' in st or 'PROCEDURE' in st:
                continue
            migr.append((f, st.strip()))

    if migr:
        von.append("""
-- =====================================================================
--  4. DOPOČTY A ČÍSELNÍKY ZO STARŠÍCH VERZIÍ
--     Potrebné len pri aktualizácii z predchádzajúcej verzie. Na novej
--     databáze nemajú čo meniť – buď sú to INSERT IGNORE, alebo dopočet
--     nad prázdnou množinou.
-- =====================================================================
""")
        predch = None
        for f, st in migr:
            if f != predch:
                von.append('-- z %s' % f)
                predch = f
            von.append(st)
            von.append('')

    von.append("""
-- =====================================================================
--  5. UPRATANIE
-- =====================================================================
DROP PROCEDURE IF EXISTS `wms_add_column`;
DROP PROCEDURE IF EXISTS `wms_add_index`;
DROP PROCEDURE IF EXISTS `wms_add_fk`;
DROP PROCEDURE IF EXISTS `wms_set_column`;

SET FOREIGN_KEY_CHECKS = 1;

-- Keď sa niečo nepodarilo, vypíše sa to tu. Prázdny výpis = všetko
-- prebehlo. Systém funguje aj bez niektorého cudzieho kľúča; stráca sa
-- len kontrola väzby na strane databázy, kód si ju robí sám.
SELECT `co` AS `Nepodarilo sa`, `detail` AS `Čoho sa to týka`
  FROM `wms_install_log`;

SELECT 'WMS – databáza je pripravená.' AS `Hotovo`;
""")

    text = '\n'.join(von)
    open(OUT, 'w', encoding='utf-8').write(text)

    print('Vytvorené: install/wms.sql')
    print('   tabuliek      : %d' % len(tabs))
    print('   stĺpcov       : %d' % sum(len(t['stlpce']) for t in tabs))
    print('   indexov       : %d' % sum(len(t['kluce']) for t in tabs))
    print('   cudzích kľúčov: %d' % sum(len(t['fky']) for t in tabs))
    print('   dátových krokov zo starších verzií: %d' % len(migr))
    print('   veľkosť       : %.0f kB' % (len(text.encode('utf-8')) / 1024))
    return 0


if __name__ == '__main__':
    sys.exit(main())
