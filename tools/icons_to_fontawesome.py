#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Prevod ikon z Bootstrap Icons na Font Awesome 6.

Systém pôvodne používal Bootstrap Icons. Tento skript prepíše všetky
výskyty `bi bi-nieco` na zodpovedajúce `fa-solid fa-nieco`, aby sa
nemuseli načítavať dve sady ikon naraz.

Skript sa dá spustiť opakovane – už prevedené ikony necháva na pokoji.

    python3 tools/icons_to_fontawesome.py          vypíše, čo by zmenil
    python3 tools/icons_to_fontawesome.py --write  zapíše zmeny
"""

import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DIRS = ['pages', 'views', 'public/assets/js', 'public/assets/css']

# Bootstrap Icons -> Font Awesome 6 (free, solid).
# Názvy sú zvolené tak, aby sedel význam, nielen tvar.
MAP = {
    '1-circle': '1', '2-circle': '2', '3-circle': '3',
    '123': 'hashtag',
    'arrow-counterclockwise': 'arrow-rotate-left',
    'arrow-down-up': 'arrows-up-down',
    'arrow-left': 'arrow-left',
    'arrow-left-right': 'right-left',
    'arrow-repeat': 'arrows-rotate',
    'arrow-right': 'arrow-right',
    'arrow-right-short': 'arrow-right',
    'bar-chart-line': 'chart-column',
    'bar-chart-steps': 'chart-simple',
    'book': 'book',
    'box-arrow-in-down': 'inbox',
    'box-arrow-right': 'right-from-bracket',
    'box-arrow-up': 'arrow-up-from-bracket',
    'box-arrow-up-right': 'arrow-up-right-from-square',
    'box-seam': 'box',
    'boxes': 'boxes-stacked',
    'building': 'building',
    'building-add': 'building-circle-arrow-right',
    'building-gear': 'building-shield',
    'buildings': 'city',
    'calendar3': 'calendar-days',
    'card-heading': 'heading',
    'card-list': 'rectangle-list',
    'caret-down-fill': 'caret-down',
    'cart': 'cart-shopping',
    'cart-plus': 'cart-plus',
    'cash-stack': 'money-bill-wave',
    'check': 'check',
    'check-circle-fill': 'circle-check',
    'check-lg': 'check',
    'check2': 'check',
    'check2-all': 'check-double',
    'check2-circle': 'circle-check',
    'check2-square': 'square-check',
    'clipboard-data': 'clipboard-list',
    'clock-history': 'clock-rotate-left',
    'compass': 'compass',
    'dash-square': 'square-minus',
    'database-add': 'database',
    'diagram-3': 'sitemap',
    'download': 'download',
    'envelope': 'envelope',
    'exclamation-triangle': 'triangle-exclamation',
    'eye': 'eye',
    'eye-slash': 'eye-slash',
    'file-earmark-arrow-up': 'file-arrow-up',
    'file-earmark-pdf': 'file-pdf',
    'file-earmark-text': 'file-lines',
    'file-text': 'file-lines',
    'files': 'copy',
    'graph-up': 'chart-line',
    'grid': 'table-cells',
    'grid-3x3': 'table-cells-large',
    'grid-3x3-gap': 'table-cells',
    'hdd-network': 'network-wired',
    'hourglass-bottom': 'hourglass-half',
    'house': 'house',
    'house-gear': 'warehouse',
    'info-circle': 'circle-info',
    'key': 'key',
    'lightbulb': 'lightbulb',
    'lightning': 'bolt',
    'link-45deg': 'link',
    'list-check': 'list-check',
    'list-ol': 'list-ol',
    'list-ul': 'list-ul',
    'lock': 'lock',
    'magic': 'wand-magic-sparkles',
    'pencil': 'pen',
    'pencil-square': 'pen-to-square',
    'people': 'users',
    'people-fill': 'users',
    'person': 'user',
    'person-badge': 'id-badge',
    'person-circle': 'circle-user',
    'person-dash': 'user-minus',
    'person-gear': 'user-gear',
    'person-plus': 'user-plus',
    'play-fill': 'play',
    'plus-circle': 'circle-plus',
    'plus-lg': 'plus',
    'plus-square': 'square-plus',
    'power': 'power-off',
    'printer': 'print',
    'save': 'floppy-disk',
    'search': 'magnifying-glass',
    'send': 'paper-plane',
    'shield': 'shield',
    'shield-check': 'shield-halved',
    'shield-exclamation': 'shield-virus',
    'shield-lock': 'user-shield',
    'signpost-split': 'signs-post',
    'speedometer2': 'gauge-high',
    'table': 'table',
    'tags': 'tags',
    'trash': 'trash',
    'truck': 'truck',
    'unlock': 'lock-open',
    'upc-scan': 'barcode',
    'upload': 'upload',
    'wrench': 'wrench',
    'x-circle': 'circle-xmark',
    'x-lg': 'xmark',
    'x-octagon': 'ban',
}

PAT = re.compile(r'\bbi bi-([a-z0-9-]+)')


def files():
    for d in DIRS:
        base = os.path.join(ROOT, d)
        for dirpath, _dirs, names in os.walk(base):
            for n in names:
                if n.endswith(('.php', '.js', '.css')):
                    yield os.path.join(dirpath, n)


def main():
    write = '--write' in sys.argv
    missing = {}
    changed = 0
    hits = 0

    for f in files():
        with open(f, encoding='utf-8') as fh:
            src = fh.read()

        def repl(m):
            nonlocal hits
            name = m.group(1)
            if name not in MAP:
                missing[name] = missing.get(name, 0) + 1
                return m.group(0)
            hits += 1
            return 'fa-solid fa-' + MAP[name]

        out = PAT.sub(repl, src)
        if out != src:
            changed += 1
            if write:
                with open(f, 'w', encoding='utf-8') as fh:
                    fh.write(out)

    print('Súborov so zmenou : %d' % changed)
    print('Prevedených ikon  : %d' % hits)
    if missing:
        print('\nBEZ PREKLADU (doplňte do MAP v tomto skripte):')
        for k, v in sorted(missing.items(), key=lambda x: -x[1]):
            print('   %-28s %dx' % (k, v))
    if not write:
        print('\nSkúšobný beh – zapíšete prepínačom --write')


if __name__ == '__main__':
    main()
