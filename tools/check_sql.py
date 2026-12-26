#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Kontrola jediného inštalačného súboru `install/wms.sql`.

Súbor sa generuje z `tools/sql/schema.sql` (tools/build_sql.py) a spúšťa
sa priamo na databáze zákazníka. Chyba v ňom sa prejaví až tam, uprostred
inštalácie, s databázou v polovičnom stave – preto sa overuje tu.

Čo sa kontroluje:

  1. Je súbor aktuálny? Keď sa zmenila schéma a súbor sa nepregeneroval,
     zákazník si nainštaluje starú databázu k novému kódu.
  2. Nie je v ňom nič, čo maže dáta (DROP TABLE, TRUNCATE, DROP DATABASE).
     Má bežať aj nad ostrou databázou.
  3. Sedia zátvorky a apostrofy v každom príkaze – nedokončený reťazec
     zhltne zvyšok súboru a MySQL ohlási chybu kdesi inde.
  4. Má každá tabuľka zo schémy svoj CREATE aj dorovnanie?
  5. Nezostal v ňom príkaz, ktorý sa nedá spustiť dvakrát?
"""

import os
import re
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
WMS = os.path.join(ROOT, 'install', 'wms.sql')
SCHEMA = os.path.join(ROOT, 'tools', 'sql', 'schema.sql')

problemy = []


def rozdel(text):
    """Rozdelí na príkazy, rešpektuje DELIMITER aj reťazce."""
    prikazy = []
    delim = ';'
    buf = ''
    i = 0
    n = len(text)
    while i < n:
        # zmena oddeľovača
        if text.startswith('DELIMITER', i) and (i == 0 or text[i - 1] == '\n'):
            koniec = text.find('\n', i)
            delim = text[i + 9:koniec].strip()
            i = koniec + 1
            buf = ''
            continue
        c = text[i]
        # komentár do konca riadka
        if text.startswith('--', i) and (i == 0 or text[i - 1] in '\n '):
            koniec = text.find('\n', i)
            koniec = n if koniec < 0 else koniec
            buf += text[i:koniec]
            i = koniec
            continue
        # reťazec
        if c == "'":
            buf += c
            i += 1
            while i < n:
                buf += text[i]
                if text[i] == '\\':
                    i += 1
                    if i < n:
                        buf += text[i]
                        i += 1
                    continue
                if text[i] == "'":
                    i += 1
                    if i < n and text[i] == "'":
                        buf += "'"
                        i += 1
                        continue
                    break
                i += 1
            continue
        if text.startswith(delim, i):
            prikazy.append(buf.strip())
            buf = ''
            i += len(delim)
            continue
        buf += c
        i += 1
    if buf.strip():
        prikazy.append(buf.strip())
    return [p for p in prikazy if p and not all(
        r.strip().startswith('--') or not r.strip() for r in p.split('\n'))]


def main():
    print('=' * 74)
    print(' KONTROLA JEDNÉHO INŠTALAČNÉHO SÚBORU install/wms.sql')
    print('=' * 74)

    if not os.path.isfile(WMS):
        print('CHYBA: install/wms.sql neexistuje – spustite tools/build_sql.py')
        return 2

    text = open(WMS, encoding='utf-8').read()

    # 1. aktuálnosť
    hotovy = subprocess.run([sys.executable, os.path.join(ROOT, 'tools', 'build_sql.py')],
                            capture_output=True, text=True)
    if hotovy.returncode != 0:
        problemy.append('build_sql.py skončil chybou: ' + hotovy.stderr.strip()[:200])
    else:
        novy = open(WMS, encoding='utf-8').read()
        if novy != text:
            problemy.append('install/wms.sql nebol aktuálny voči schema.sql – '
                            'teraz je pregenerovaný, skontrolujte zmeny')
        text = novy
    print('1) aktuálnosť voči schéme ....... %s'
          % ('CHYBA' if problemy else 'OK'))

    # 2. nič, čo maže
    zakazane = {
        r'\bDROP\s+TABLE\b': 'DROP TABLE',
        r'\bDROP\s+DATABASE\b': 'DROP DATABASE',
        r'\bTRUNCATE\b': 'TRUNCATE',
        r'\bDELETE\s+FROM\b': 'DELETE FROM',
        r'\bDROP\s+COLUMN\b': 'DROP COLUMN',
    }
    nasiel = []
    for vzor, nazov in zakazane.items():
        for m in re.finditer(vzor, text, re.I):
            riadok = text[:m.start()].count('\n') + 1
            # `wms_install_log` je pomocná tabuľka tohto súboru, nie dáta
            okolie = text[m.start():m.start() + 120]
            if 'wms_install_log' in okolie:
                continue
            nasiel.append('%s na riadku %d' % (nazov, riadok))
    if nasiel:
        problemy.extend('install/wms.sql obsahuje ' + x +
                        ' – súbor má bežať aj nad ostrou databázou' for x in nasiel)
    print('2) nič, čo by zmazalo dáta ...... %s' % ('CHYBA' if nasiel else 'OK'))

    # 3. zátvorky a apostrofy
    prikazy = rozdel(text)
    zle = 0
    for p in prikazy:
        bez = re.sub(r"'(?:[^'\\]|\\.|'')*'", "''", p)
        bez = re.sub(r'--[^\n]*', '', bez)
        if bez.count('(') != bez.count(')'):
            problemy.append('nevyvážené zátvorky: ' + ' '.join(p.split())[:90])
            zle += 1
        if bez.count("'") % 2:
            problemy.append('nedokončený reťazec: ' + ' '.join(p.split())[:90])
            zle += 1
    print('3) zátvorky a apostrofy ......... %s (%d príkazov)'
          % ('CHYBA' if zle else 'OK', len(prikazy)))

    # 4. tabuľky zo schémy
    schema = open(SCHEMA, encoding='utf-8').read()
    tabs = set(re.findall(r'CREATE TABLE `([a-z0-9_]+)`', schema))
    vytvorene = set(re.findall(r'CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`', text))
    dorovnane = set(re.findall(r"CALL wms_add_column\('([a-z0-9_]+)'", text))
    chyba = sorted((tabs - vytvorene) | (tabs - dorovnane))
    for t in chyba:
        problemy.append('tabuľka „%s" je v schéme, ale v install/wms.sql chýba' % t)
    print('4) všetky tabuľky zo schémy ..... %s (%d tabuliek)'
          % ('CHYBA' if chyba else 'OK', len(tabs)))

    # 5. opakovateľnosť
    neopakovatelne = []
    for p in prikazy:
        h = ' '.join(p.split()).upper()
        if h.startswith('CREATE TABLE ') and 'IF NOT EXISTS' not in h:
            neopakovatelne.append(p[:80])
        if h.startswith('ALTER TABLE ') and 'CALL' not in h:
            neopakovatelne.append(p[:80])
        if h.startswith('INSERT INTO '):
            neopakovatelne.append(p[:80])
    for x in neopakovatelne:
        problemy.append('príkaz sa nedá spustiť druhýkrát: ' + ' '.join(x.split()))
    print('5) dá sa spustiť opakovane ...... %s'
          % ('CHYBA' if neopakovatelne else 'OK'))

    print('-' * 74)
    if not problemy:
        print('VÝSLEDOK:  OK – inštalačný súbor je úplný, bezpečný a opakovateľný.')
        print('-' * 74)
        return 0
    print('VÝSLEDOK:  CHYBA – nájdených %d problémov' % len(problemy))
    print('-' * 74)
    for p in problemy[:40]:
        print('   ' + p)
    return 1


if __name__ == '__main__':
    sys.exit(main())
