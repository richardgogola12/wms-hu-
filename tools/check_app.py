#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
KONTROLA INTEGRITY APLIKÁCIE (nezávislá od bežiaceho PHP/MySQL):

  1. každá routa v index.php má existujúci súbor v pages/
  2. každé právo použité v Auth::can() / Auth::require() existuje v schéme
  3. každý typ dokladu v ENUM zodpovedá mape v doc_type_name()
  4. všetky include/require cesty existujú
  5. základná kontrola vyváženosti PHP tagov a zátvoriek

Použitie: python3 tools/check_app.py
"""
import glob
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
problems = []
notes = []


def read(p):
    with open(os.path.join(ROOT, p), encoding='utf-8') as f:
        return f.read()


def php_files():
    for dp, dn, fn in os.walk(ROOT):
        dn[:] = [d for d in dn if d not in ('.git', 'node_modules', 'portal')]   # portal = samostatná aplikácia predajcu
        for f in fn:
            if f.endswith('.php'):
                yield os.path.relpath(os.path.join(dp, f), ROOT)


# ---------------------------- 0. duplicitné deklarácie
print('\n0) DUPLICITNÉ DEKLARÁCIE (spôsobujú fatal error / HTTP 500)')
decl_fn = {}
decl_cls = {}
for f in php_files():
    src = read(f)
    # Kód v reťazcoch (napr. náhradná trieda v dymovom teste) nie je
    # deklarácia – heredoc odstránime, inak by sme hlásili falošnú duplicitu.
    # Ukončovač môže byť aj súčasťou výrazu – „STUB);" pri str_replace().
    src = re.sub(r"<<<'?(\w+)'?\n.*?\n\1\s*\)*\s*[;,]", "''", src, flags=re.S)
    for m in re.finditer(r'^\s*function\s+(\w+)\s*\(', src, re.M):
        # metódy tried majú pred sebou modifikátor – tie preskočíme
        line = src[src.rfind('\n', 0, m.start()) + 1:m.end()]
        if re.search(r'\b(public|private|protected|static|abstract)\b', line):
            continue
        decl_fn.setdefault(m.group(1), []).append(f)
    for m in re.finditer(r'^\s*(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+(\w+)', src, re.M):
        decl_cls.setdefault(m.group(1), []).append(f)

dups = 0
for name, files in sorted(decl_fn.items()):
    if len(files) > 1:
        problems.append(f'Funkcia "{name}" je deklarovaná {len(files)}× ({", ".join(files)}) – PHP skončí fatal chybou')
        print(f'   CHYBA funkcia {name}() deklarovaná {len(files)}×: {", ".join(files)}')
        dups += 1
for name, files in sorted(decl_cls.items()):
    if len(files) > 1:
        problems.append(f'Trieda "{name}" je deklarovaná {len(files)}× ({", ".join(files)})')
        print(f'   CHYBA trieda {name} deklarovaná {len(files)}×: {", ".join(files)}')
        dups += 1
if not dups:
    print(f'   OK   {len(decl_fn)} funkcií a {len(decl_cls)} tried, žiadna duplicita')

# ------------------------------------------------------- 1. routy
print('=' * 74)
print(' KONTROLA INTEGRITY APLIKÁCIE')
print('=' * 74)

index = read('public/index.php')
routes = re.findall(r"'(\w+)'\s*=>\s*\['(\w+\.php)'\s*,\s*(null|'[\w.]+')\]", index)
print(f'\n1) ROUTY V index.php: {len(routes)}')
for page, fname, perm in routes:
    path = os.path.join('pages', fname)
    if os.path.isfile(os.path.join(ROOT, path)):
        print(f'   OK   {page:<16} -> pages/{fname:<20} právo: {perm}')
    else:
        problems.append(f'Routa "{page}" ukazuje na neexistujúci súbor pages/{fname}')
        print(f'   CHYBA {page:<16} -> pages/{fname} NEEXISTUJE')

# stránky, ktoré existujú, ale nie sú v routeri
routed = {f for _, f, _ in routes}
for f in sorted(os.listdir(os.path.join(ROOT, 'pages'))):
    if f.endswith('.php') and f not in routed:
        notes.append(f'Súbor pages/{f} nie je namapovaný v routeri')

# ------------------------------------------- 1a. odkazy url() vs. routy
print('\n1a) ODKAZY url() V ŠABLÓNACH')
route_names = {p for p, _, _ in routes}
link_bad = 0
for f in php_files():
    if not (f.startswith('pages/') or f.startswith('views/')):
        continue
    if f.startswith('pages/scan/'):
        continue                     # terminál má vlastný router a funkciu surl()
    # (?<![\w$]) zabráni tomu, aby sa do vzoru chytilo aj surl(
    for m in re.finditer(r"(?<![\w$])url\('(\w+)'", read(f)):
        if m.group(1) not in route_names:
            problems.append(f'{f}: odkaz url(\'{m.group(1)}\') na neexistujúcu routu')
            print(f"   CHYBA {f}: url('{m.group(1)}') – taká routa nie je")
            link_bad += 1
if not link_bad:
    print('   OK   všetky odkazy url() smerujú na existujúce routy')

# ------------------------------------------------- 1b. routy skenera
scan_idx = read('public/scan/index.php')
scan_routes = re.findall(r"'(\w+)'\s*=>\s*'(\w+\.php)'", scan_idx)
print(f'\n1b) ROUTY TERMINÁLU (public/scan): {len(scan_routes)}')
for page, fname in scan_routes:
    path = os.path.join('pages', 'scan', fname)
    if os.path.isfile(os.path.join(ROOT, path)):
        print(f'   OK   {page:<12} -> pages/scan/{fname}')
    else:
        problems.append(f'Routa skenera "{page}" -> pages/scan/{fname} NEEXISTUJE')
        print(f'   CHYBA {page:<12} -> pages/scan/{fname} NEEXISTUJE')

# overenie, že skener nevolá neexistujúce surl() ciele
scan_pages = set()
for f in php_files():
    if f.startswith('pages/scan/') or f.startswith('public/scan/'):
        for tgt in re.findall(r"surl\(\s*'(\w+)'", read(f)):
            scan_pages.add(tgt)
known = {p for p, _ in scan_routes}
for t in sorted(scan_pages - known):
    problems.append(f'surl("{t}") odkazuje na neexistujúcu routu skenera')
    print(f'   CHYBA surl("{t}") – taká routa v skeneri neexistuje')
if not (scan_pages - known):
    print('   OK   všetky surl() odkazy smerujú na existujúce routy')

# --------------------------------------------------- 2. práva
schema = read('tools/sql/schema.sql')
schema_perms = set(re.findall(r"^\('([\w.]+)','[^']*','[^']*'\)", schema, re.M))
schema_perms |= set(re.findall(r"\('([\w.]+)','[^']+','(?:Systém|Číselníky|Doklady|Sklad|Inventúra|Prehľady|Správa)'\)", schema))

used_perms = set()
for f in php_files():
    src = read(f)
    used_perms |= set(re.findall(r"Auth::can\(\s*'([\w.]+)'", src))
    used_perms |= set(re.findall(r"Auth::require\(\s*'([\w.]+)'", src))
    used_perms |= set(re.findall(r"Auth::canAny\(\[([^\]]+)\]", src)) and set()
    for grp in re.findall(r"Auth::canAny\(\[([^\]]+)\]", src):
        used_perms |= set(re.findall(r"'([\w.]+)'", grp))
used_perms |= {p for _, _, p in routes if p != 'null'}
used_perms = {p.strip("'") for p in used_perms}

# Auth::canDoc() skladá práva dynamicky: doc.{in|out|transfer}.{view|edit|post|cancel}
candoc = False
for f in php_files():
    if 'Auth::canDoc(' in read(f):
        candoc = True
        break
if candoc:
    for k in ('in', 'out', 'transfer'):
        for a in ('view', 'edit', 'post', 'cancel'):
            used_perms.add(f'doc.{k}.{a}')

print(f'\n2) PRÁVA: v schéme {len(schema_perms)}, použitých v kóde {len(used_perms)}')
missing = sorted(used_perms - schema_perms)
if missing:
    for m in missing:
        problems.append(f'Právo "{m}" sa používa v kóde, ale nie je v schéme (tabuľka permissions)')
        print(f'   CHYBA právo "{m}" nie je definované v schéme')
else:
    print('   OK   všetky použité práva existujú v tabuľke permissions')

unused_perms = sorted(schema_perms - used_perms)
if unused_perms:
    notes.append('Práva definované, ale nekontrolované v kóde: ' + ', '.join(unused_perms))

# --------------------------------------- 3. doc_type: schéma vs. helpers
enum_types = set()
m = re.search(r"`doc_type`\s+ENUM\(([^)]*)\)", schema)
if m:
    enum_types = set(re.findall(r"'(\w+)'", m.group(1)))
helpers = read('src/helpers.php')
# Register typov je v doc_types(); doc_type_name() z neho len číta.
m2 = re.search(r"function doc_types\(\).*?return \[(.*?)\n    \];", helpers, re.S)
reg = m2.group(1) if m2 else ''
map_types = set(re.findall(r"'(\w+)'\s*=>\s*\['name'", reg))

print(f'\n3) TYPY DOKLADOV: ENUM {sorted(enum_types)}')
if enum_types == map_types:
    print('   OK   register doc_types() presne zodpovedá ENUM v schéme')
else:
    problems.append(f'Nesúlad typov dokladov: ENUM={sorted(enum_types)}, doc_types={sorted(map_types)}')
    print(f'   CHYBA doc_types() = {sorted(map_types)}')

# Každý typ musí mať smer a príznak, inak by sa rozsypali práva aj zásoba.
bad_dir = []
for code in map_types:
    mm = re.search(r"'" + code + r"'\s*=>\s*\[(.*?)\]", reg, re.S)
    body = mm.group(1) if mm else ''
    if not re.search(r"'dir'\s*=>\s*'(in|out|transfer)'", body):
        bad_dir.append(code)
    elif "'manual'" not in body:
        bad_dir.append(code)
if bad_dir:
    problems.append('Typy dokladov bez platného smeru alebo príznaku manual: '
                    + ', '.join(sorted(bad_dir)))
    print('   CHYBA chýba dir/manual: ' + ', '.join(sorted(bad_dir)))
else:
    print('   OK   každý typ má smer (in/out/transfer) aj príznak manual')

# Zoznam typov sa nesmie znova opisovať po stránkach.
hardcoded = []
for rel in sorted(php_files()):
    if rel in ('src/helpers.php', 'tools/check_app.py'):
        continue
    txt = read(rel)
    if re.search(r"\['PR',\s*'VY'\s*,\s*'PP'", txt) or re.search(r"\['PR'\s*,\s*'VY'\]", txt):
        hardcoded.append(rel)
if hardcoded:
    notes.append('Zoznam typov dokladov opísaný mimo doc_types(): ' + ', '.join(hardcoded))

# ------------------------------------------------ 4. include cesty
print('\n4) INCLUDE / REQUIRE CESTY')
bad = 0
for f in php_files():
    src = read(f)
    base = os.path.dirname(os.path.join(ROOT, f))
    for m in re.finditer(r"(?:include|require)(?:_once)?\s+__DIR__\s*\.\s*'([^']+)'\s*(\.?)", src):
        inc, cont = m.group(1), m.group(2)
        if cont == '.':
            # cesta pokračuje premennou (napr. . $ROUTES[...]) – overí sa len adresár
            d = os.path.normpath(os.path.join(base, os.path.dirname(inc.lstrip('/'))))
            if not os.path.isdir(d):
                problems.append(f'{f}: include do neexistujúceho adresára {inc}')
                print(f'   CHYBA {f} -> adresár {inc}')
                bad += 1
            continue
        target = os.path.normpath(os.path.join(base, inc.lstrip('/')))
        if not os.path.isfile(target):
            problems.append(f'{f}: include neexistujúceho súboru {inc}')
            print(f'   CHYBA {f} -> {inc}')
            bad += 1
if not bad:
    print('   OK   všetky include/require cesty ukazujú na existujúce súbory')

# --------------------------------------- 5. vyváženosť zátvoriek/tagov
print('\n5) SYNTAKTICKÁ HYGIENA (zátvorky – lexer rešpektuje reťazce, komentáre a heredoc)')


def strip_php_strings(src):
    """Vráti PHP kód bez obsahu reťazcov, komentárov a heredoc blokov."""
    out = []
    i, n = 0, len(src)
    inphp = False
    st = None
    q = None
    while i < n:
        c = src[i]
        if not inphp:
            if src.startswith('<?php', i):
                inphp = True; i += 5; continue
            if src.startswith('<?=', i):
                inphp = True; i += 3; continue
            i += 1; continue
        if st is None and src.startswith('?>', i):
            inphp = False; i += 2; out.append(';'); continue
        if st == 'sq':
            if c == '\\': i += 2; continue
            if c == "'": st = None
            i += 1; out.append(' '); continue
        if st == 'dq':
            if c == '\\': i += 2; continue
            if c == '"': st = None
            i += 1; out.append(' '); continue
        if st == 'lc':
            if c == '\n': st = None; out.append(c)
            i += 1; continue
        if st == 'bc':
            if src.startswith('*/', i): st = None; i += 2; continue
            i += 1; continue
        if st == 'hd':
            if c == '\n':
                j = i + 1
                while j < n and src[j] in ' \t': j += 1
                if src.startswith(q, j) and (j + len(q) >= n
                        or not (src[j + len(q)].isalnum() or src[j + len(q)] == '_')):
                    st = None; i = j + len(q); continue
            i += 1; continue
        if c == "'": st = 'sq'; i += 1; out.append(' '); continue
        if c == '"': st = 'dq'; i += 1; out.append(' '); continue
        if src.startswith('//', i) or c == '#': st = 'lc'; i += 1; continue
        if src.startswith('/*', i): st = 'bc'; i += 2; continue
        if src.startswith('<<<', i):
            j = i + 3
            while j < n and src[j] in ' \t': j += 1
            qc = None
            if j < n and src[j] in '"\'':
                qc = src[j]; j += 1
            k = j
            while k < n and (src[k].isalnum() or src[k] == '_'): k += 1
            q = src[j:k]
            if qc: k += 1
            st = 'hd'; i = k; continue
        out.append(c); i += 1
    return ''.join(out)


def php_balance(src):
    """Presné počítanie zátvoriek v PHP kóde.
    Ignoruje obsah reťazcov (aj apostrofy vnútri dvojitých úvodzoviek),
    komentárov a heredoc/nowdoc blokov."""
    i, n = 0, len(src)
    depth = {'{': 0, '(': 0, '[': 0}
    inphp = False
    st = None
    q = None
    while i < n:
        c = src[i]
        if not inphp:
            if src.startswith('<?php', i):
                inphp = True; i += 5; continue
            if src.startswith('<?=', i):
                inphp = True; i += 3; continue
            i += 1; continue
        if st is None and src.startswith('?>', i):
            inphp = False; i += 2; continue
        if st == 'sq':
            if c == '\\': i += 2; continue
            if c == "'": st = None
            i += 1; continue
        if st == 'dq':
            if c == '\\': i += 2; continue
            if c == '"': st = None
            i += 1; continue
        if st == 'lc':
            if c == '\n': st = None
            i += 1; continue
        if st == 'bc':
            if src.startswith('*/', i): st = None; i += 2; continue
            i += 1; continue
        if st == 'heredoc':
            if c == '\n':
                j = i + 1
                while j < n and src[j] in ' \t': j += 1
                if src.startswith(q, j) and (j + len(q) >= n
                        or not (src[j + len(q)].isalnum() or src[j + len(q)] == '_')):
                    st = None; i = j + len(q); continue
            i += 1; continue
        if c == "'": st = 'sq'; i += 1; continue
        if c == '"': st = 'dq'; i += 1; continue
        if src.startswith('//', i) or c == '#': st = 'lc'; i += 1; continue
        if src.startswith('/*', i): st = 'bc'; i += 2; continue
        if src.startswith('<<<', i):
            j = i + 3
            while j < n and src[j] in ' \t': j += 1
            qc = None
            if j < n and src[j] in '"\'':
                qc = src[j]; j += 1
            k = j
            while k < n and (src[k].isalnum() or src[k] == '_'): k += 1
            q = src[j:k]
            if qc: k += 1
            st = 'heredoc'; i = k; continue
        if c in '{([': depth[c] += 1
        elif c == '}': depth['{'] -= 1
        elif c == ')': depth['('] -= 1
        elif c == ']': depth['['] -= 1
        i += 1
    return depth, st


bad = 0
for f in php_files():
    depth, st = php_balance(read(f))
    names = {'{': 'zložené', '(': 'okrúhle', '[': 'hranaté'}
    for k, v in depth.items():
        if v != 0:
            problems.append(f'{f}: nevyvážené {names[k]} zátvorky (rozdiel {v:+d})')
            print(f'   CHYBA {f}: nevyvážené {names[k]} zátvorky ({v:+d})')
            bad += 1
    if st is not None:
        problems.append(f'{f}: neuzavretý {st} (reťazec alebo komentár)')
        print(f'   CHYBA {f}: neuzavretý blok ({st})')
        bad += 1
if not bad:
    print('   OK   zátvorky vo všetkých súboroch vyvážené')

# ---------------------------- 5a. skutočný PHP lint (ak je k dispozícii)
print('\n5a) PHP LINT (php -l)')
import shutil, subprocess
if shutil.which('php'):
    lint_bad = 0
    lint_cnt = 0
    for f in php_files():
        lint_cnt += 1
        r = subprocess.run(['php', '-l', os.path.join(ROOT, f)],
                           capture_output=True, text=True)
        if r.returncode != 0:
            msg = (r.stdout + r.stderr).strip().split('\n')[0]
            problems.append(f'{f}: {msg}')
            print(f'   CHYBA {f}: {msg}')
            lint_bad += 1
    if not lint_bad:
        print(f'   OK   {lint_cnt} súborov prešlo prekladačom PHP')
else:
    print('   PRESKOČENÉ – php nie je v systéme, platí len vlastný lexer nižšie')

# ---------------------------- 5b. alternatívna syntax (if: … endif)
print('\n5b) ALTERNATÍVNA SYNTAX ŠABLÓN (if: … endif)')

ALT_KW = {'if': 'endif', 'foreach': 'endforeach', 'for': 'endfor',
          'while': 'endwhile', 'switch': 'endswitch'}


def alt_balance(code):
    """Spočíta otvárače alternatívnej syntaxe párovaním zátvoriek.
    Nevyvážené endif je pre PHP fatálna chyba, ktorú kontrola zátvoriek
    nevidí – preto samostatná kontrola."""
    opens = {k: 0 for k in ALT_KW}
    for m in re.finditer(r'\b(if|elseif|foreach|for|while|switch)\b\s*\(', code):
        kw = m.group(1)
        i = code.index('(', m.end() - 1)
        depth = 0
        while i < len(code):
            if code[i] == '(':
                depth += 1
            elif code[i] == ')':
                depth -= 1
                if depth == 0:
                    break
            i += 1
        j = i + 1
        while j < len(code) and code[j] in ' \t\r\n':
            j += 1
        if j < len(code) and code[j] == ':' and not code.startswith('::', j):
            if kw != 'elseif':
                opens[kw] += 1
    closes = {k: len(re.findall(r'\b' + v + r'\b', code)) for k, v in ALT_KW.items()}
    return opens, closes


bad = 0
for f in php_files():
    code = strip_php_strings(read(f))
    o, c = alt_balance(code)
    for k, endk in ALT_KW.items():
        if o[k] != c[k]:
            problems.append(f'{f}: {o[k]}× "{k}:" ale {c[k]}× "{endk}" (rozdiel {o[k] - c[k]:+d})')
            print(f'   CHYBA {f}: {k}: {o[k]} vs {endk}: {c[k]} ({o[k] - c[k]:+d})')
            bad += 1
if not bad:
    print('   OK   všetky if:/foreach: majú svoj endif/endforeach')

# ---------------------------- 6. CSRF v POST formulároch
print('\n6) OCHRANA CSRF')
bad = 0
checked = 0
for f in php_files():
    src = read(f)
    for m in re.finditer(r'<form[^>]*method=["\']post["\'][^>]*>', src, re.I):
        end = src.find('</form>', m.end())
        body = src[m.end():end if end > 0 else m.end() + 1500]
        checked += 1
        if 'csrf_field()' not in body and 'name="csrf"' not in body:
            problems.append(f'{f}: POST formulár bez csrf_field() (riadok ~{src[:m.start()].count(chr(10)) + 1})')
            print(f'   CHYBA {f}: POST formulár bez csrf_field() '
                  f'(riadok ~{src[:m.start()].count(chr(10)) + 1})')
            bad += 1
if not bad:
    print(f'   OK   všetkých {checked} POST formulárov má CSRF token')

# ---------------------------- 7. presmerovanie po vypísaní hlavičky
#
# Keď sa header('Location: …') zavolá až po vložení scan_header.php alebo
# header.php, PHP vypíše „Cannot modify header information – headers already
# sent". Je to tichá chyba, ktorá sa prejaví až v prevádzke, preto ju
# hľadáme priamo v zdroji.
#
# Vetvy obrazoviek končia vložením päty a návratom; tam sa sledovanie
# vynuluje, lebo ďalší kód sa už vykonáva v inej vetve.
print('\n7) PRESMEROVANIE PO VÝSTUPE (headers already sent)')
bad = 0
scanned = 0
HEAD_RE = re.compile(r'include[^;]*?(scan_header|views/header)\.php')
FOOT_RE = re.compile(r'include[^;]*?(scan_footer|views/footer)\.php')
LOC_RE = re.compile(r'''header\s*\(\s*['"]Location:''')
for f in php_files():
    rel = f.replace('\\', '/')
    if not (rel.startswith('pages/') or '/pages/' in rel
            or rel.startswith('views/') or '/views/' in rel):
        continue
    scanned += 1
    printed = False
    for i, line in enumerate(read(f).split('\n'), 1):
        if HEAD_RE.search(line):
            printed = True
            continue
        if FOOT_RE.search(line) or re.match(r'^\s{0,4}(return;|exit;)\s*$', line):
            printed = False
            continue
        if printed and LOC_RE.search(line):
            problems.append(f'{f}:{i}: header(Location) po vložení hlavičky')
            print(f'   CHYBA {f}:{i}: presmerovanie až po vypísaní hlavičky')
            bad += 1
if not bad:
    print(f'   OK   {scanned} obrazoviek presmerúva ešte pred výstupom')

# ---------------------------- 8. premenné v spoločných šablónach
#
# views/header.php a views/footer.php sa vkladajú doprostred stránky,
# takže bežia v jej premenných. Keď si v nich zavedieme premennú menom
# $items, prepíše stránke jej vlastné položky dokladu a tá sa rozsype.
# Preto musí mať každá premenná v tele spoločnej šablóny vlastnú
# predponu. Telá funkcií majú svoj rozsah, tie sa nekontrolujú.
print('\n8) PREMENNÉ V SPOLOČNÝCH ŠABLÓNACH (views/)')


def strip_function_bodies(src):
    """Vyhodí telá funkcií – tie majú vlastný rozsah premenných."""
    out = []
    i = 0
    n = len(src)
    while i < n:
        m = re.compile(r'\bfunction\b[^;{]*\{').search(src, i)
        if not m:
            out.append(src[i:])
            break
        out.append(src[i:m.start()])
        depth = 1
        j = m.end()
        while j < n and depth:
            if src[j] == '{':
                depth += 1
            elif src[j] == '}':
                depth -= 1
            j += 1
        i = j
    return ''.join(out)


SHARED = ['views/header.php', 'views/footer.php']
SAFE_RE = re.compile(r'^(PAGE_|CURRENT_|RIBBON|TREE|tree|tr[A-Z]|hdr|ftr|_)')
ASSIGN_RE = re.compile(r'\$([A-Za-z_]\w*)\s*=(?!=)')
FOREACH_RE = re.compile(r'foreach\s*\(.*?\bas\b(.*?)\)', re.S)
VARS_RE = re.compile(r'\$([A-Za-z_]\w*)')

bad = 0
checked = 0
for f in SHARED:
    if not os.path.exists(os.path.join(ROOT, f)):
        continue
    src = strip_function_bodies(strip_php_strings(read(f)))
    names = set(ASSIGN_RE.findall(src))
    for m in FOREACH_RE.finditer(src):
        names |= set(VARS_RE.findall(m.group(1)))
    checked += len(names)
    for nm in sorted(names):
        if SAFE_RE.match(nm) or nm.isupper():
            continue
        problems.append(f'{f}: premenná ${nm} môže prepísať premennú stránky')
        print(f'   CHYBA {f}: ${nm} – doplňte predponu (napr. $hdr{nm[:1].upper()}{nm[1:]})')
        bad += 1
if not bad:
    print(f'   OK   {checked} premenných spoločných šablón nekoliduje so stránkami')

# ---------------------------- 9. volania neexistujúcich funkcií v JavaScripte
#
# Prehliadač na chybu „funkcia neexistuje" neupozorní nikoho – skript sa
# ticho zastaví a ovládací prvok prestane fungovať. Presne takto prestalo
# fungovať vyhľadávanie tovaru, keď sa do app.js dostali volania escHtml()
# bez samotnej funkcie.
print('\n9) JAVASCRIPT – VOLANIA NEEXISTUJÚCICH FUNKCIÍ')

JS_DIR = os.path.join(ROOT, 'public', 'assets', 'js')

# Čo prehliadač vie sám. Zoznam je zámerne krátky – radšej doplniť meno,
# než vypnúť kontrolu.
JS_GLOBALS = {
    'alert', 'confirm', 'prompt', 'fetch', 'setTimeout', 'clearTimeout',
    'setInterval', 'clearInterval', 'parseInt', 'parseFloat', 'isNaN',
    'String', 'Number', 'Boolean', 'Array', 'Object', 'Date', 'Math',
    'JSON', 'Promise', 'Map', 'Set', 'RegExp', 'Error', 'encodeURIComponent',
    'decodeURIComponent', 'encodeURI', 'decodeURI', 'FormData', 'URLSearchParams',
    'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle',
    'CustomEvent', 'Event', 'MutationObserver', 'IntersectionObserver',
    'console', 'document', 'window', 'navigator', 'localStorage',
    'sessionStorage', 'location', 'history', 'Intl', 'Blob', 'URL',
    'if', 'for', 'while', 'switch', 'catch', 'return', 'function', 'typeof',
    'new', 'else', 'do', 'try', 'await', 'async', 'of', 'in', 'delete', 'void',
}

# Za „definované" sa berie aj premenná a parameter – do oboch sa dá uložiť
# funkcia a zavolať ju. Kontrola tým trochu zmäkne, ale stále chytí to
# podstatné: meno, ktoré v kóde nie je vôbec.
DEF_RE = re.compile(
    r'(?:^|\s)function\s+(\w+)\s*\('        # function x(
    r'|(?:const|let|var)\s+(\w+)'             # const/let/var x
    r'|window\.(\w+)\s*='                    # window.x =
    r'|catch\s*\(\s*(\w+)'                  # catch (e)
    , re.M)
# Parametre funkcií: function (a, b) aj (a, b) =>
PARAM_RE = re.compile(r'function\s*\w*\s*\(([^)]*)\)|\(([^)]*)\)\s*=>|(\w+)\s*=>')
CALL_RE = re.compile(r'(?<![.\w$])([A-Za-z_$][\w$]*)\s*\(')

js_files = sorted(glob.glob(os.path.join(JS_DIR, '*.js'))) if os.path.isdir(JS_DIR) else []
defined = set()
for f in js_files:
    src = read(os.path.relpath(f, ROOT))
    for m in DEF_RE.finditer(src):
        for g in m.groups():
            if g:
                defined.add(g)
    for m in PARAM_RE.finditer(src):
        for g in m.groups():
            if not g:
                continue
            for part in g.split(','):
                part = part.strip().lstrip('.').split('=')[0].strip()
                if re.fullmatch(r'[A-Za-z_$][\w$]*', part):
                    defined.add(part)

js_missing = []
for f in js_files:
    rel = os.path.relpath(f, ROOT)
    src = read(rel)
    # reťazce a komentáre preč – v nich nie sú volania
    clean = re.sub(r'/\*.*?\*/', ' ', src, flags=re.S)
    clean = re.sub(r'(^|\s)//[^\n]*', ' ', clean)
    clean = re.sub(r"'[^'\n]*'|\"[^\"\n]*\"|`[^`]*`", "''", clean)
    for m in CALL_RE.finditer(clean):
        name = m.group(1)
        if name in defined or name in JS_GLOBALS:
            continue
        js_missing.append((rel, name))

if js_missing:
    seen = set()
    for rel, name in js_missing:
        if (rel, name) in seen:
            continue
        seen.add((rel, name))
        problems.append(f'{rel}: volanie neexistujúcej funkcie {name}()')
        print(f'   CHYBA {rel}: {name}() nikde nie je definovaná')
else:
    print(f'   OK   {len(js_files)} súborov, {len(defined)} funkcií, '
          f'žiadne volanie do prázdna')

# ---------------------------- 10. JSON rozhranie: čo JS posiela a čo PHP vie
#
# Uložené zostavy prestali fungovať tak, že sa v prehliadači volala
# operácia, ktorú PHP nepoznalo – stránka nič nenahlásila, len ticho
# nič neurobila. Preto sa teraz porovnáva, či na každú akciu (`act`)
# a operáciu (`op`), ktorú posiela JavaScript, existuje v `pages/api.php`
# vetva, a naopak, či v PHP nezostala vetva, ktorú už nikto nevolá.
print('\n10) JSON ROZHRANIE – AKCIE A OPERÁCIE')

api_src = open(os.path.join(ROOT, 'pages', 'api.php'), encoding='utf-8').read()
php_acts = set(re.findall(r"case\s+'([a-z_]+)'\s*:", api_src))
php_ops  = set(re.findall(r"\$sub\s*===\s*'([a-z_]+)'", api_src))

js_acts, js_ops = {}, {}
for f in sorted(glob.glob(os.path.join(ROOT, 'public', 'assets', 'js', '*.js'))):
    src = open(f, encoding='utf-8').read()
    rel = 'public/assets/js/' + os.path.basename(f)
    for m in re.finditer(r"act=([a-z_]+)", src):
        js_acts.setdefault(m.group(1), rel)
    for m in re.finditer(r"\bop\s*:\s*'([a-z_]+)'", src):
        js_ops.setdefault(m.group(1), rel)

api_bad = []
for a, rel in sorted(js_acts.items()):
    if a not in php_acts:
        api_bad.append(f'{rel}: volá akciu api „{a}", pages/api.php ju nepozná')
for o, rel in sorted(js_ops.items()):
    if o not in php_ops:
        api_bad.append(f'{rel}: volá operáciu „{o}", pages/api.php ju nepozná')

for o in sorted(php_ops - set(js_ops)):
    notes.append(f'pages/api.php: operáciu „{o}" nikde v JavaScripte nikto nevolá')

if api_bad:
    for b in api_bad:
        problems.append(b)
        print(f'   CHYBA {b}')
else:
    print(f'   OK   {len(js_acts)} akcií a {len(js_ops)} operácií má svoju vetvu v PHP')

# ---------------------------- 11. obsluha data-* mimo svojho kontajnera
#
# „Zásielka sa nedá zabaliť" vznikla tak, že poslucháč pre
# `data-toggle-box` visel na páse kariet, ale tlačidlá s tým atribútom
# sú v tele stránky. Klik sa k obsluhe nikdy nedostal a nič sa nestalo –
# žiadna chyba, žiadna hláška. Tu sa hľadá presne to: poslucháč pripojený
# na jeden konkrétny prvok, ktorý obsluhuje atribút používaný aj inde.
print('\n11) OBSLUHA data-* ATRIBÚTOV')

LISTENER = re.compile(
    r'(\w+)\.addEventListener\(\s*[\'"](?:click|change|input|submit)[\'"]', re.S)

# kde sa ktorý atribút v šablónach používa
tpl_use = {}
for f in (glob.glob(os.path.join(ROOT, 'pages', '**', '*.php'), recursive=True)
          + glob.glob(os.path.join(ROOT, 'views', '*.php'))):
    rel = os.path.relpath(f, ROOT).replace(os.sep, '/')
    for m in re.finditer(r'\bdata-([a-z0-9-]+)\s*=', open(f, encoding='utf-8').read()):
        tpl_use.setdefault(m.group(1), set()).add(rel)

# poslucháči pripojené na konkrétny prvok (nie document/window)
scoped = []
for f in sorted(glob.glob(os.path.join(ROOT, 'public', 'assets', 'js', '*.js'))):
    src = open(f, encoding='utf-8').read()
    rel = 'public/assets/js/' + os.path.basename(f)
    for m in LISTENER.finditer(src):
        host = m.group(1)
        if host in ('document', 'window', 'self'):
            continue
        # telo poslucháča: po zátvorkách až po jeho koniec (hrubý odhad
        # podľa zanorenia zložených zátvoriek)
        i = src.find('{', m.end())
        if i < 0:
            continue
        d, j = 0, i
        while j < len(src):
            if src[j] == '{':
                d += 1
            elif src[j] == '}':
                d -= 1
                if d == 0:
                    break
            j += 1
        body = src[i:j]
        for a in set(re.findall(r'\[data-([a-z0-9-]+)\]', body)):
            scoped.append((rel, host, a))

attr_bad = []
for rel, host, a in sorted(set(scoped)):
    users = tpl_use.get(a, set())
    # pás kariet sa vykresľuje z views/ribbon.php – tam je to v poriadku
    outside = {u for u in users if u != 'views/ribbon.php'}
    if host == 'rb' and outside:
        attr_bad.append(
            f'{rel}: data-{a} obsluhuje len pás kariet, ale používa sa v '
            + ', '.join(sorted(outside)[:3]))

# Akcie, ktoré pás kariet posiela cez data-grid-act, musia mať obsluhu.
# Tlač a Strom sa kedysi obsluhovali len v grid.js a na obrazovke bez
# mriežky nerobili nič – tlačidlo bolo vidieť, ale bolo mŕtve.
rb_txt = open(os.path.join(ROOT, 'views', 'ribbon.php'), encoding='utf-8').read()
posiela = set(re.findall(r"'grid'\s*=>\s*'([a-z]+)'", rb_txt))
obsluha = set()
for f in glob.glob(os.path.join(ROOT, 'public', 'assets', 'js', '*.js')):
    js = open(f, encoding='utf-8').read()
    obsluha |= set(re.findall(r"case '([a-z]+)':", js))
    obsluha |= set(re.findall(r'data-grid-act="([a-z]+)"', js))
for a in sorted(posiela - obsluha):
    attr_bad.append(f'views/ribbon.php: akcia pásu „{a}" nemá v JavaScripte obsluhu')

if attr_bad:
    for b in attr_bad:
        problems.append(b)
        print(f'   CHYBA {b}')
else:
    print(f'   OK   {len(tpl_use)} atribútov a {len(posiela)} akcií pásu má obsluhu')

# ---------------------------- 12. skripty v útržkoch pre modálne okno
#
# Modálne okno berie zo stránky len to, čo je označené `data-frag`.
# Skript za týmto blokom sa zahodí a formulár, ktorý si ním niečo
# dopĺňa, odošle prázdne hodnoty. Takto sa nedalo pridať nové
# blokovanie zásoby: výber riadka nenaplnil skryté políčka.
print('\n12) SKRIPTY V ÚTRŽKOCH PRE MODÁLNE OKNO')

frag_bad = []
frag_cnt = 0
for f in sorted(glob.glob(os.path.join(ROOT, 'pages', '*.php'))):
    src = open(f, encoding='utf-8').read()
    if 'data-frag' not in src:
        continue
    frag_cnt += 1
    rel = 'pages/' + os.path.basename(f)
    # koniec útržku: zodpovedajúci </div> k <div data-frag>
    # od konca otváracej značky <div data-frag ...>, so zanorením 1
    start = src.index('>', src.index('data-frag')) + 1
    depth, i = 1, start
    end = len(src)
    while i < len(src):
        if src.startswith('<div', i):
            depth += 1
            i += 4
            continue
        if src.startswith('</div>', i):
            depth -= 1
            if depth == 0:
                end = i
                break
            i += 6
            continue
        i += 1
    for m in re.finditer(r'<script\b', src):
        if m.start() > end:
            frag_bad.append(
                f'{rel}:{src[:m.start()].count(chr(10)) + 1}: <script> je za blokom '
                'data-frag – v modálnom okne sa zahodí')

if frag_bad:
    for b in frag_bad:
        problems.append(b)
        print(f'   CHYBA {b}')
else:
    print(f'   OK   {frag_cnt} obrazoviek s útržkom, skripty sú vnútri')

# ---------------------------- 13. prepínacie karty formulára
#
# Karta bez svojej stránky (alebo naopak) sa nijako neprejaví – len po
# kliknutí zostane prázdno. Preto sa páruje, čo `sheet_tabs()` vypíše,
# s tým, čo má stránka napísané.
print('\n13) PREPÍNACIE KARTY FORMULÁRA')

sheet_bad = []
sheet_cnt = 0
for f in sorted(glob.glob(os.path.join(ROOT, 'pages', '*.php'))):
    src = open(f, encoding='utf-8').read()
    if 'hx-sheet' not in src:
        continue
    sheet_cnt += 1
    rel = 'pages/' + os.path.basename(f)

    # kľúče z volania sheet_tabs([...]) – 'kluc' => [
    keys = []
    m = re.search(r'sheet_tabs\(\s*\[(.*?)\]\s*\)', src, re.S)
    if m:
        keys = re.findall(r"'([a-z0-9_]+)'\s*=>", m.group(1))
    pages = re.findall(r'data-sheet-page="([a-z0-9_]+)"', src)

    if not keys:
        sheet_bad.append(f'{rel}: hx-sheet bez volania sheet_tabs()')
        continue
    for k in keys:
        if k not in pages:
            sheet_bad.append(f'{rel}: karta „{k}" nemá svoju stránku data-sheet-page')
    for k in pages:
        if k not in keys:
            sheet_bad.append(f'{rel}: stránka „{k}" nemá svoju kartu v sheet_tabs()')
    if pages and src.count('hx-sheet-page active') != 1:
        sheet_bad.append(f'{rel}: práve jedna stránka musí byť označená ako active')

if sheet_bad:
    for b in sheet_bad:
        problems.append(b)
        print(f'   CHYBA {b}')
else:
    print(f'   OK   {sheet_cnt} formulárov s kartami, každá karta má svoju stránku')

# ---------------------------- 14. zaradenie obrazoviek v páse kariet
#
# `ribbon_screen_kind()` rozhoduje, čo bude na karte Prehľad. Preklep v
# názve obrazovky sa nijako neprejaví – karta sa len potichu zostaví
# zle. A obrazovka so serverovou mriežkou ($GRID_PAGE), ktorá v registri
# chýba, by prišla o filtre aj uložené zostavy.
print('\n14) ZARADENIE OBRAZOVIEK V PÁSE KARIET')

rb_src = open(os.path.join(ROOT, 'views', 'ribbon.php'), encoding='utf-8').read()
kinds = {}
for nazov in ('grid', 'report', 'list'):
    m = re.search(r'static \$' + nazov + r' = \[(.*?)\];', rb_src, re.S)
    if m:
        for k in re.findall(r"'([a-z_0-9]+)'", m.group(1)):
            kinds.setdefault(k, []).append(nazov)

idx_src = open(os.path.join(ROOT, 'public', 'index.php'), encoding='utf-8').read()
routes = set(re.findall(r"'([a-z0-9_]+)'\s*=>\s*\['[a-z0-9_]+\.php'", idx_src))

rb_bad = []
for k, kde in sorted(kinds.items()):
    if k not in routes:
        rb_bad.append(f'views/ribbon.php: „{k}" v zozname {kde[0]} nie je routa')
    if len(kde) > 1:
        rb_bad.append(f'views/ribbon.php: „{k}" je naraz v {" aj ".join(kde)}')

# obrazovky so serverovou mriežkou musia byť zaradené
for f in sorted(glob.glob(os.path.join(ROOT, 'pages', '*.php'))):
    name = os.path.basename(f)[:-4]
    if '$GRID_PAGE' not in open(f, encoding='utf-8').read():
        continue
    if name not in kinds:
        rb_bad.append(
            f'views/ribbon.php: obrazovka „{name}" má serverovú mriežku, '
            'ale v ribbon_screen_kind() nie je – príde o filtre a zostavy')

if rb_bad:
    for b in rb_bad:
        problems.append(b)
        print(f'   CHYBA {b}')
else:
    print(f'   OK   {len(kinds)} obrazoviek zaradených, mriežky nechýbajú')

# ------------------------------------------------------------ výsledok
print('\n' + '-' * 74)
if notes:
    print('POZNÁMKY (nie sú chyby):')
    for n in notes:
        print(f'   · {n}')
    print()
if problems:
    print(f'VÝSLEDOK:  CHYBA – {len(problems)} problémov')
    for p in problems:
        print(f'   ! {p}')
    print('-' * 74)
    sys.exit(1)
print('VÝSLEDOK:  OK – aplikácia je konzistentná.')
print('-' * 74)
