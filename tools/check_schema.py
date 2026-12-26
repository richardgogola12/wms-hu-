#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
KONTROLA KONZISTENCIE: databázová schéma vs. SQL dotazy v PHP kóde.

Postup:
  1. naparsuje tools/sql/schema.sql -> mapa tabuľka => zoznam stĺpcov
  2. pre každý PHP súbor vytiahne všetky SQL reťazce
  3. PRVÝ PRIECHOD: zo všetkých SQL v súbore zozbiera mapu alias -> tabuľka
     (dotazy sú často skladané z viacerých PHP reťazcov, napr. $base . " ORDER BY ...",
      preto sa aliasy vyhodnocujú na úrovni celého súboru)
  4. DRUHÝ PRIECHOD: overí každý odkaz `alias.stlpec` proti schéme
  5. overí holé stĺpce v jednotabuľkových dotazoch
  6. overí kľúče polí v DB::insert('tabulka', [...]) a DB::update('tabulka', [...])

Použitie:  python3 tools/check_schema.py
Návratový kód: 0 = v poriadku, 1 = nájdené problémy
"""
import glob
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SCHEMA = os.path.join(ROOT, 'tools', 'sql', 'schema.sql')

# tabuľky mimo našej schémy (systémové katalógy MySQL)
TOOLS_WITH_SQL = {'selftest.php'}

SYSTEM_TABLES = {
    'information_schema', 'information_schema.tables', 'information_schema.columns',
    'mysql', 'performance_schema', 'sys', 'dual',
}

SQL_KEYWORDS = {
    'select', 'from', 'where', 'and', 'or', 'not', 'join', 'left', 'right', 'inner',
    'outer', 'on', 'as', 'group', 'by', 'order', 'having', 'limit', 'offset', 'insert',
    'into', 'values', 'update', 'set', 'delete', 'distinct', 'count', 'sum', 'coalesce',
    'max', 'min', 'avg', 'case', 'when', 'then', 'else', 'end', 'null', 'is', 'in',
    'exists', 'between', 'like', 'asc', 'desc', 'union', 'all', 'duplicate', 'key',
    'for', 'share', 'lock', 'mode', 'cross', 'straight_join', 'replace',
}

SQL_FUNCTIONS = {
    'now', 'curdate', 'curtime', 'date_format', 'date_sub', 'date_add', 'datediff',
    'interval', 'month', 'year', 'day', 'if', 'ifnull', 'concat', 'concat_ws',
    'substr', 'substring', 'length', 'lower', 'upper', 'trim', 'round', 'abs',
    'greatest', 'least', 'cast', 'convert', 'signed', 'unsigned', 'char', 'decimal',
    'current_timestamp', 'true', 'false', 'default', 'binary', 'collate',
    'minute', 'hour', 'second', 'week', 'quarter', 'microsecond', 'greatest', 'least',
    '__var__', '__odku__', '__uvar__',
}


# --------------------------------------------------------------- 1. schéma
def parse_schema(path):
    with open(path, encoding='utf-8') as f:
        sql = f.read()
    tables = {}
    for m in re.finditer(r'CREATE TABLE\s+`(\w+)`\s*\((.*?)\n\)\s*ENGINE', sql, re.S | re.I):
        name, body = m.group(1), m.group(2)
        cols = []
        for line in body.split('\n'):
            cm = re.match(r'`(\w+)`\s+[A-Za-z]', line.strip())
            if cm:
                cols.append(cm.group(1))
        tables[name] = cols
    return tables


def parse_enums(path):
    """Mapa tabuľka -> stĺpec -> povolené hodnoty pre ENUM stĺpce.

    MySQL do ENUM stĺpca iné hodnoty nepustí. V striktnom režime zapísanie
    neznámej hodnoty skončí chybou, bez neho sa ticho uloží prázdny
    reťazec – a doklad či objednávka potom zmizne zo všetkých zoznamov.
    Preto má zmysel porovnať hodnoty v kóde so schémou.
    """
    with open(path, encoding='utf-8') as f:
        sql = f.read()
    out = {}
    for m in re.finditer(r'CREATE TABLE\s+`(\w+)`\s*\((.*?)\n\)\s*ENGINE', sql, re.S | re.I):
        name, body = m.group(1), m.group(2)
        cols = {}
        for line in body.split('\n'):
            em = re.match(r"`(\w+)`\s+ENUM\s*\((.*?)\)", line.strip(), re.I)
            if em:
                cols[em.group(1)] = {v for v in re.findall(r"'([^']*)'", em.group(2))}
        if cols:
            out[name] = cols
    return out


def find_duplicate_columns(path):
    """Nájde stĺpce, ktoré sú v jednej tabuľke definované dvakrát.

    MySQL takú tabuľku vôbec nevytvorí (chyba 1060), takže čistá
    inštalácia by skončila na pol ceste. Zvyčajne to vznikne tak, že sa
    do schémy prilepí stĺpec z migrácie, ktorý tam už dávno je.
    """
    with open(path, encoding='utf-8') as f:
        sql = f.read()
    out = []
    for m in re.finditer(r'CREATE TABLE\s+`(\w+)`\s*\((.*?)\n\)\s*ENGINE', sql, re.S | re.I):
        name, body = m.group(1), m.group(2)
        cols = []
        for line in body.split('\n'):
            cm = re.match(r'`(\w+)`\s+[A-Za-z]', line.strip())
            if cm:
                cols.append(cm.group(1))
        seen = set()
        for c in cols:
            if c in seen and (name, c) not in out:
                out.append((name, c))
            seen.add(c)
    return out


# ---------------------------------------------- 2. SQL reťazce z PHP kódu
SQL_HINT = re.compile(
    r'\b(SELECT|INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO|FROM|JOIN|WHERE'
    r'|ORDER\s+BY|GROUP\s+BY)\b', re.I)


def extract_sql_strings(php):
    out = []
    for m in re.finditer(r"'((?:[^'\\]|\\.)*)'|\"((?:[^\"\\]|\\.)*)\"", php, re.S):
        s = m.group(1) if m.group(1) is not None else m.group(2)
        if s and len(s) > 12 and SQL_HINT.search(s):
            # PHP únikové sekvencie – v SQL je apostrof, nie spätná lomka
            out.append(s.replace("\\'", "'").replace('\\"', '"'))
    return out


def normalize(sql):
    sql = re.sub(r'\{?\$[A-Za-z_]\w*(?:\[[^\]]*\]|->\w+)*\}?', ' __VAR__ ', sql)
    sql = re.sub(r'ON\s+DUPLICATE\s+KEY\s+UPDATE', ' __ODKU__ ', sql, flags=re.I)
    sql = re.sub(r'@\w+', ' __UVAR__ ', sql)
    return sql


# ------------------------------------------------ 3. tabuľky a aliasy
TABLE_REF = re.compile(
    r'\b(?:FROM|JOIN|UPDATE|INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO)\s+`?(\w+)`?'
    r'(?:\s+(?:AS\s+)?(?!ON\b|SET\b|WHERE\b|VALUES\b|USING\b|LEFT\b|RIGHT\b|INNER\b'
    r'|JOIN\b|CROSS\b|GROUP\b|ORDER\b|LIMIT\b|HAVING\b|SELECT\b|FOR\b|AND\b|OR\b)(\w+))?',
    re.I)

DERIVED_ALIAS = re.compile(r'\)\s*(?:AS\s+)?(\w+)', re.I)


def collect_aliases(sqls, tables, errors, ctx):
    """Prvý priechod – mapa alias -> tabuľka pre celý súbor."""
    alias_map = {}
    ambiguous = set()
    used = set()
    for raw in sqls:
        sql = normalize(raw)
        for m in TABLE_REF.finditer(sql):
            tbl, alias = m.group(1), m.group(2)
            if tbl.lower() in SQL_KEYWORDS or tbl.startswith('__'):
                continue
            # systémové databázy MySQL nie sú súčasťou našej schémy
            if tbl.lower() in SYSTEM_TABLES or '.' in tbl:
                continue
            if tbl not in tables:
                errors.append((ctx, 'TABUĽKA', tbl, 'neexistuje v schéme', raw[:110]))
                continue
            used.add(tbl)
            for key in filter(None, (tbl, alias)):
                if key.lower() in SQL_KEYWORDS or key.startswith('__'):
                    continue
                if key in alias_map and alias_map[key] != tbl:
                    ambiguous.add(key)
                alias_map[key] = tbl
    for a in ambiguous:
        alias_map.pop(a, None)
    return alias_map, used, ambiguous


def check_columns(sqls, tables, alias_map, errors, ctx):
    """Druhý priechod – overenie alias.stlpec a holých stĺpcov."""
    for raw in sqls:
        sql = normalize(raw)
        ignore = {a.lower() for a in DERIVED_ALIAS.findall(sql)} | {'values'}

        for m in re.finditer(r'\b(\w+)\.(\w+)\b', sql):
            alias, col = m.group(1), m.group(2)
            if alias.lower() in SQL_KEYWORDS or alias.lower() in ignore or alias.startswith('__'):
                continue
            tbl = alias_map.get(alias)
            if not tbl:
                continue
            if col not in tables[tbl]:
                errors.append((ctx, 'STĹPEC', f'{alias}.{col}',
                               f'tabuľka `{tbl}` taký stĺpec nemá', raw[:110]))

        local = {m.group(1) for m in TABLE_REF.finditer(sql) if m.group(1) in tables}
        if len(local) == 1 and '(SELECT' not in sql.upper() and '__VAR__' not in sql:
            tbl = next(iter(local))
            cols = tables[tbl]
            clean = re.sub(r"'[^']*'", ' ', sql)
            clean = re.sub(r':\w+', ' ', clean)
            clean = re.sub(r'\b\w+\.\w+\b', ' ', clean)
            for m in re.finditer(r'\b([A-Za-z_]\w*)\b', clean):
                ident = m.group(1)
                low = ident.lower()
                if (low in SQL_KEYWORDS or low in SQL_FUNCTIONS or low in ignore
                        or ident.startswith('__') or ident == tbl or ident in alias_map):
                    continue
                if clean[m.end():m.end() + 1].strip().startswith('('):
                    continue
                if ident not in cols:
                    errors.append((ctx, 'STĹPEC', f'{tbl}.{ident}',
                                   'jednotabuľkový dotaz – tabuľka taký stĺpec nemá', raw[:110]))


# ----------------------------------------- 3b. hodnoty v ENUM stĺpcoch
ENUM_CMP = re.compile(r"(?:(\w+)\.)?`?(\w+)`?\s*(?:=|!=|<>)\s*'([^']*)'")
ENUM_IN = re.compile(r"(?:(\w+)\.)?`?(\w+)`?\s+(?:NOT\s+)?IN\s*\(([^)]*)\)", re.I)


def _enum_candidates(col, tbl, local, enums):
    """Ktoré ENUM definície môže daný stĺpec v tomto dotaze znamenať."""
    if tbl:
        d = enums.get(tbl, {})
        return [(tbl, d[col])] if col in d else []
    out = []
    for t in local:
        d = enums.get(t, {})
        if col in d:
            out.append((t, d[col]))
    return out


def check_enum_values(sqls, tables, alias_map, enums, errors, ctx):
    """Overí, že porovnávané a zapisované hodnoty ENUM stĺpec naozaj má."""
    for raw in sqls:
        sql = normalize(raw)
        local = {m.group(1) for m in TABLE_REF.finditer(sql) if m.group(1) in tables}

        pairs = []
        for m in ENUM_CMP.finditer(sql):
            pairs.append((m.group(1), m.group(2), [m.group(3)]))
        for m in ENUM_IN.finditer(sql):
            vals = re.findall(r"'([^']*)'", m.group(3))
            if vals:
                pairs.append((m.group(1), m.group(2), vals))

        for alias, col, vals in pairs:
            tbl = alias_map.get(alias) if alias else None
            if alias and not tbl:
                continue
            cands = _enum_candidates(col, tbl, local, enums)
            if not cands:
                continue
            for v in vals:
                if v == '' or v.startswith('__'):
                    continue
                if any(v in allowed for _, allowed in cands):
                    continue
                where = cands[0][0] if len(cands) == 1 else '/'.join(t for t, _ in cands)
                allowed = sorted(set().union(*[a for _, a in cands]))
                errors.append((ctx, 'ENUM', f'{where}.{col}',
                               f"hodnota '{v}' nie je v zozname: " + ', '.join(allowed),
                               raw[:110]))


# ------------------------------- 4. DB::insert / DB::update kontrola kľúčov
INSERT_CALL = re.compile(r"DB::(insert|update)\(\s*'(\w+)'\s*,\s*\[", re.S)
ARRAY_KEY = re.compile(r"'(\w+)'\s*=>")


def array_body(php, open_pos):
    """Text polia, ktoré začína na `[` na pozícii open_pos.

    Hranaté zátvorky sa počítajú, aby vnútorné `$row['kľúč']` telo
    neukončilo. Pôvodná verzia používala nenáročný regex a telo si
    odrezala pri prvom `]` – kľúče za ním sa nikdy nekontrolovali.
    Tak prešla nepovšimnutá chýbajúca `document_items`.`unit_factor`.
    """
    depth = 0
    i = open_pos
    n = len(php)
    while i < n:
        ch = php[i]
        if ch in "'\"":
            q = ch
            i += 1
            while i < n and php[i] != q:
                i += 2 if php[i] == '\\' else 1
        elif ch == '[':
            depth += 1
        elif ch == ']':
            depth -= 1
            if depth == 0:
                return php[open_pos + 1:i]
        i += 1
    return ''


def top_level_keys(body):
    """Kľúče priamo v tele – nie tie z vnorených polí."""
    out = []
    depth = 0
    i = 0
    n = len(body)
    while i < n:
        ch = body[i]
        if ch in "'\"":
            q = ch
            j = i + 1
            while j < n and body[j] != q:
                j += 2 if body[j] == '\\' else 1
            if depth == 0:
                m = re.match(r"\s*=>", body[j + 1:])
                if m and re.fullmatch(r'\w+', body[i + 1:j]):
                    out.append(body[i + 1:j])
            i = j + 1
            continue
        if ch in '[(':
            depth += 1
        elif ch in '])':
            depth -= 1
        i += 1
    return out


def check_array_calls(php, tables, errors, ctx):
    for m in INSERT_CALL.finditer(php):
        kind, tbl = m.group(1), m.group(2)
        if tbl not in tables:
            errors.append((ctx, 'TABUĽKA', tbl, f'DB::{kind}(): neexistuje v schéme', ''))
            continue
        body = array_body(php, m.end() - 1)
        for key in top_level_keys(body):
            if key not in tables[tbl]:
                errors.append((ctx, 'STĹPEC', f'{tbl}.{key}',
                               f'volanie DB::{kind}() – tabuľka taký stĺpec nemá', ''))


def check_enum_arrays(php, enums, errors, ctx):
    """ENUM hodnoty podstrčené cez DB::insert() / DB::update()."""
    for m in INSERT_CALL.finditer(php):
        kind, tbl = m.group(1), m.group(2)
        cols = enums.get(tbl)
        if not cols:
            continue
        body = array_body(php, m.end() - 1)
        for km in re.finditer(r"'(\w+)'\s*=>\s*'([^']*)'", body):
            col, val = km.group(1), km.group(2)
            if col in cols and val != '' and val not in cols[col]:
                errors.append((ctx, 'ENUM', f'{tbl}.{col}',
                               f"DB::{kind}() ukladá '{val}', povolené je: "
                               + ', '.join(sorted(cols[col])), ''))


# ------------------------------- 4b. čistá inštalácia vs. aktualizovaná
#
# `schema.sql` sa píše ručne a migrácie k nemu pribúdajú zvlášť. Keď sa
# cudzí kľúč alebo index pridá len do migrácie, čistá inštalácia ho
# nemá – a tie dve databázy sa potom správajú inak. Konkrétne:
# `fk_doc_so (documents.sales_order_id → orders) ON DELETE SET NULL`
# chýbal v schéme, takže na čerstvej inštalácii zmazanie objednávky
# nechalo doklad ukazovať na neexistujúci riadok.
#
# Porovnáva sa, čo migrácie pridávajú (ADD CONSTRAINT / ADD KEY aj cez
# wms_add_fk / wms_add_index), s tým, čo je v schéme.

FK_SCHEMA  = re.compile(r'CONSTRAINT\s+`([a-z0-9_]+)`', re.I)
IDX_SCHEMA = re.compile(r'(?:UNIQUE\s+)?KEY\s+`([a-z0-9_]+)`', re.I)
FK_MIG     = re.compile(r"(?:ADD\s+CONSTRAINT\s+`([a-z0-9_]+)`"
                        r"|wms_add_fk\s*\(\s*'[a-z0-9_]+'\s*,\s*'([a-z0-9_]+)')", re.I)
IDX_MIG    = re.compile(r"(?:ADD\s+(?:UNIQUE\s+)?KEY\s+`([a-z0-9_]+)`"
                        r"|wms_add_index\s*\(\s*'[a-z0-9_]+'\s*,\s*'([a-z0-9_]+)')", re.I)


def check_install_parity():
    """Čo migrácie pridajú a schéma nemá – a naopak."""
    schema_sql = open(SCHEMA, encoding='utf-8').read()
    in_schema = set(FK_SCHEMA.findall(schema_sql)) | set(IDX_SCHEMA.findall(schema_sql))

    chyby = []
    for mig in sorted(glob.glob(os.path.join(os.path.dirname(SCHEMA), 'migrate_*.sql'))):
        txt = open(mig, encoding='utf-8').read()
        rel = 'install/' + os.path.basename(mig)
        # tabuľky, ktoré migrácia sama zakladá, už svoje kľúče nesú v CREATE
        vlastne = set(re.findall(r'CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`([a-z0-9_]+)`', txt, re.I))
        for m in list(FK_MIG.finditer(txt)) + list(IDX_MIG.finditer(txt)):
            meno = m.group(1) or m.group(2)
            if not meno or meno in in_schema:
                continue
            # kľúč pridaný k tabuľke, ktorú tá istá migrácia zakladá, je v poriadku
            okolie = txt[max(0, m.start() - 400):m.start()]
            tabulka = re.findall(r'`([a-z0-9_]+)`', okolie)
            if tabulka and tabulka[-1] in vlastne:
                continue
            chyby.append(f'{rel}: „{meno}" pridáva len migrácia, '
                         f'v schema.sql chýba – čistá inštalácia ho mať nebude')
    return chyby


# ------------------------------------------------------------------ 5. beh
def main():
    if not os.path.isfile(SCHEMA):
        print('CHYBA: nenájdený', SCHEMA)
        return 2

    tables = parse_schema(SCHEMA)
    enums = parse_enums(SCHEMA)
    print('=' * 74)
    print(' KONTROLA DATABÁZOVEJ SCHÉMY vs. SQL DOTAZY V KÓDE')
    print('=' * 74)
    print(f'Tabuliek v schéme: {len(tables)}')
    for t in sorted(tables):
        print(f'   {t:<22}{len(tables[t]):>3} stĺpcov')
    print()

    dups = find_duplicate_columns(SCHEMA)
    if dups:
        print('DUPLICITNÉ STĹPCE V SCHÉME – MySQL takú tabuľku nevytvorí:')
        for t, c in dups:
            print(f'   CHYBA {t}.{c} je definovaný dvakrát')
        print()

    parity = check_install_parity()
    if parity:
        print('ČISTÁ INŠTALÁCIA vs. AKTUALIZOVANÁ – kľúče a indexy sa rozchádzajú:')
        for p_ in parity:
            print(f'   CHYBA {p_}')
        print()

    errors = [('tools/sql/schema.sql', 'STĹPEC', f'{t}.{c}',
               'je v schéme definovaný dvakrát', '') for t, c in dups]
    errors += [(p_.split(': ', 1)[0], 'KĽÚČ',
                p_.split('„')[1].split('"')[0] if '„' in p_ else '?',
                'pridáva len migrácia, v schema.sql chýba – '
                'čistá inštalácia ho mať nebude', '')
               for p_ in parity]
    used_tables = set()
    all_ambiguous = {}
    files = sql_count = 0

    for dirpath, dirnames, filenames in os.walk(ROOT):
        dirnames[:] = [d for d in dirnames if d not in ('.git', 'node_modules', 'portal')]
        for fn in sorted(filenames):
            if not fn.endswith('.php'):
                continue
            path = os.path.join(dirpath, fn)
            # Nástroje väčšinou SQL nemajú; testy a opravné skripty áno
            # a práve ich SQL sa oplatí kontrolovať rovnako ako aplikáciu.
            if os.path.basename(dirpath) == 'tools' and fn not in TOOLS_WITH_SQL:
                continue
            rel = os.path.relpath(path, ROOT)
            with open(path, encoding='utf-8') as f:
                php = f.read()
            files += 1
            sqls = extract_sql_strings(php)
            sql_count += len(sqls)
            alias_map, used, amb = collect_aliases(sqls, tables, errors, rel)
            used_tables |= used
            if amb:
                all_ambiguous[rel] = amb
            check_columns(sqls, tables, alias_map, errors, rel)
            check_array_calls(php, tables, errors, rel)
            check_enum_values(sqls, tables, alias_map, enums, errors, rel)
            check_enum_arrays(php, enums, errors, rel)

    print(f'Prehľadaných PHP súborov : {files}')
    print(f'Analyzovaných SQL úsekov : {sql_count}')
    print(f'Kontrolovaných ENUM stĺpcov: '
          f'{sum(len(c) for c in enums.values())} v {len(enums)} tabuľkách')
    print()

    unused = sorted(set(tables) - used_tables)
    if unused:
        print('Tabuľky bez priameho SQL dotazu (používajú sa cez DB::insert/update alebo FK):')
        for t in unused:
            print(f'   · {t}')
        print()

    if all_ambiguous:
        print('Aliasy použité pre viac tabuliek v rámci súboru (kontrola preskočená):')
        for f, al in all_ambiguous.items():
            print(f'   · {f}: {", ".join(sorted(al))}')
        print()

    print('-' * 74)
    if not errors:
        print('VÝSLEDOK:  OK – tabuľky, stĺpce aj hodnoty v ENUM stĺpcoch sú v poriadku.')
        print('-' * 74)
        return 0

    uniq, seen = [], set()
    for e in errors:
        k = (e[0], e[1], e[2], e[3])
        if k not in seen:
            seen.add(k)
            uniq.append(e)

    print(f'VÝSLEDOK:  CHYBA – nájdených {len(uniq)} problémov')
    print('-' * 74)
    for ctx, kind, name, msg, snippet in uniq:
        print(f'[{kind}] {name}')
        print(f'    súbor  : {ctx}')
        print(f'    problém: {msg}')
        if snippet:
            print(f'    SQL    : {" ".join(snippet.split())[:100]}...')
        print()
    return 1


if __name__ == '__main__':
    sys.exit(main())
