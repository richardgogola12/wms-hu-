#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Zostavenie tlačiteľnej príručky z docs/prirucka.md.

Vytvorí:
    docs/prirucka.html      – príručka na čítanie v prehliadači aj na tlač
                              (Ctrl+P, A4, zlomy strán, obsah s odkazmi)
    docs/prirucka.pdf       – hotové PDF s obsahom a číslovaním strán
    docs/prirucka-web.html  – tá istá príručka ako stránka v aplikácii
                              (zobrazuje ju pages/prirucka.php)
    public/assets/prirucka.css – vzhľad tej stránky

Použitie:
    python3 tools/build_docs.py            zostaví všetko
    python3 tools/build_docs.py --html     bez PDF

Skript nepotrebuje žiadne knižnice naviac. Na prevod textu používa pandoc,
ak je nainštalovaný; inak si vystačí s vlastným jednoduchým prevodom
markdownu, takže príručka sa dá zostaviť aj na holom serveri.
"""

import html
import os
import re
import shutil
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, 'docs', 'prirucka.md')
OUT_HTML = os.path.join(ROOT, 'docs', 'prirucka.html')
OUT_PDF = os.path.join(ROOT, 'docs', 'prirucka.pdf')
OUT_WEB = os.path.join(ROOT, 'docs', 'prirucka-web.html')
OUT_WEBCSS = os.path.join(ROOT, 'public', 'assets', 'prirucka.css')
TMP_DIR = os.path.join(ROOT, 'storage', 'tmp')

PAGEBREAK = '<div class="pagebreak"></div>'
MARKER = 'XXPAGEBREAKXX'


# ----------------------------------------------------------------------
# vstup
# ----------------------------------------------------------------------
def read_source():
    with open(SRC, encoding='utf-8') as fh:
        text = fh.read()

    meta = {'title': 'Príručka', 'subtitle': '', 'lang': 'sk'}
    m = re.match(r'^---\s*\n(.*?)\n---\s*\n', text, re.S)
    if m:
        for line in m.group(1).splitlines():
            if ':' in line:
                k, v = line.split(':', 1)
                meta[k.strip()] = v.strip().strip('"').strip("'")
        text = text[m.end():]

    # \newpage je značka pre pandoc; pre HTML z nej urobíme zlom strany
    text = re.sub(r'^\\newpage[ \t]*$', MARKER, text, flags=re.M)
    return meta, text


# ----------------------------------------------------------------------
# prevod markdownu
# ----------------------------------------------------------------------
def convert(text):
    if shutil.which('pandoc'):
        return pandoc(text)
    sys.stderr.write('  pandoc nenájdený – použije sa vlastný prevod\n')
    return fallback(text)


def pandoc(text):
    res = subprocess.run(
        ['pandoc', '--from', 'markdown+smart', '--to', 'html5',
         '--no-highlight', '--wrap=none'],
        input=text, capture_output=True, text=True
    )
    if res.returncode != 0:
        sys.stderr.write(res.stderr)
        sys.exit('  prevod pandocom zlyhal')
    return res.stdout


def fallback(text):
    """Núdzový prevod – pokryje to, čo príručka skutočne používa."""
    out = []
    lines = text.split('\n')
    i = 0
    in_code = in_quote = False
    list_kind = None

    def inline(s):
        s = html.escape(s)
        s = re.sub(r'`([^`]+)`', r'<code>\1</code>', s)
        s = re.sub(r'\*\*([^*]+)\*\*', r'<strong>\1</strong>', s)
        s = re.sub(r'(?<!\*)\*([^*]+)\*(?!\*)', r'<em>\1</em>', s)
        return s

    def close_list():
        nonlocal list_kind
        if list_kind:
            out.append('</%s>' % list_kind)
            list_kind = None

    def close_quote():
        nonlocal in_quote
        if in_quote:
            out.append('</blockquote>')
            in_quote = False

    while i < len(lines):
        ln = lines[i]
        if ln.startswith('```'):
            close_list()
            close_quote()
            out.append('</pre>' if in_code else '<pre>')
            in_code = not in_code
            i += 1
            continue
        if in_code:
            out.append(html.escape(ln))
            i += 1
            continue

        if ln.strip() == MARKER:
            close_list()
            close_quote()
            out.append(MARKER)
            i += 1
            continue

        hm = re.match(r'^(#{1,4})\s+(.*)$', ln)
        if hm:
            close_list()
            close_quote()
            lvl = len(hm.group(1))
            txt = hm.group(2).strip()
            out.append('<h%d id="%s">%s</h%d>' % (lvl, slug(txt), inline(txt), lvl))
            i += 1
            continue

        if ln.startswith('>'):
            close_list()
            if not in_quote:
                out.append('<blockquote>')
                in_quote = True
            body = ln[1:].strip()
            out.append('<p>%s</p>' % inline(body) if body else '')
            i += 1
            continue

        if ln.strip().startswith('|'):
            close_list()
            close_quote()
            rows = []
            while i < len(lines) and lines[i].strip().startswith('|'):
                rows.append(lines[i].strip())
                i += 1
            out.append(simple_table(rows, inline))
            continue

        lm = re.match(r'^\s*([-*])\s+(.*)$', ln)
        om = re.match(r'^\s*(\d+)[.)]\s+(.*)$', ln)
        if lm or om:
            close_quote()
            kind = 'ul' if lm else 'ol'
            if list_kind != kind:
                close_list()
                out.append('<%s>' % kind)
                list_kind = kind
            out.append('<li>%s</li>' % inline((lm or om).group(2)))
            i += 1
            continue

        if ln.strip() == '':
            close_list()
            close_quote()
            i += 1
            continue

        close_list()
        para = [ln]
        i += 1
        while i < len(lines) and lines[i].strip() != '' \
                and not re.match(r'^(#{1,4}\s|>|\s*[-*]\s|\s*\d+[.)]\s|\||```)', lines[i]) \
                and lines[i].strip() != MARKER:
            para.append(lines[i])
            i += 1
        out.append('<p>%s</p>' % inline(' '.join(x.strip() for x in para)))

    close_list()
    close_quote()
    return '\n'.join(out)


def simple_table(rows, inline):
    cells = [[c.strip() for c in r.strip('|').split('|')] for r in rows]
    cells = [c for c in cells if not all(re.fullmatch(r':?-{2,}:?', x or '-') for x in c)]
    if not cells:
        return ''
    head, body = cells[0], cells[1:]
    out = ['<table>', '<thead><tr>'
           + ''.join('<th>%s</th>' % inline(c) for c in head) + '</tr></thead>', '<tbody>']
    for r in body:
        out.append('<tr>' + ''.join('<td>%s</td>' % inline(c) for c in r) + '</tr>')
    out += ['</tbody>', '</table>']
    return '\n'.join(out)


def slug(t):
    t = t.lower()
    for a, b in zip('áäčďéíľĺňóôŕšťúýž', 'aacdeillnoorstuyz'):
        t = t.replace(a, b)
    t = re.sub(r'[^a-z0-9]+', '-', t).strip('-')
    return t or 'x'


# ----------------------------------------------------------------------
# úprava vygenerovaného HTML
# ----------------------------------------------------------------------
def is_part(txt):
    return txt.upper().startswith('ČASŤ')


def strip_tags(s):
    return re.sub(r'<[^>]+>', '', s)


def headings(body):
    """Zoznam nadpisov v poradí, ako sú v texte – pre obsah."""
    found = []
    for m in re.finditer(r'<h([12])\s+id="([^"]+)"[^>]*>(.*?)</h\1>', body, re.S):
        lvl = int(m.group(1))
        txt = strip_tags(m.group(3)).strip()
        kind = 'part' if (lvl == 1 and is_part(txt)) else ('chapter' if lvl == 1 else 'section')
        found.append({'kind': kind, 'id': m.group(2), 'text': txt})
    return found


def decorate(body):
    """Z častí urobí samostatné strany, pred každou kapitolou zlomí stranu."""
    def repl(m):
        txt = strip_tags(m.group(2)).strip()
        if is_part(txt):
            return ('%s<div class="part"><h1 id="%s" class="part-title">%s</h1></div>'
                    % (PAGEBREAK, m.group(1), m.group(2)))
        return '%s<h1 id="%s" class="chapter">%s</h1>' % (PAGEBREAK, m.group(1), m.group(2))

    body = re.sub(r'<h1\s+id="([^"]+)"[^>]*>(.*?)</h1>', repl, body, flags=re.S)

    # vlastné značky zlomu z markdownu a zdvojené zlomy zrušíme
    body = body.replace('<p>%s</p>' % MARKER, PAGEBREAK).replace(MARKER, PAGEBREAK)
    body = re.sub(r'(%s\s*)+' % re.escape(PAGEBREAK), PAGEBREAK + '\n', body)
    body = body.lstrip()
    if body.startswith(PAGEBREAK):
        body = body[len(PAGEBREAK):].lstrip()
    return body


def toc_html(items):
    rows = ['<nav class="toc"><h1 class="chapter">Obsah</h1>', '<ul>']
    for it in items:
        if it['kind'] == 'part':
            rows.append('<li class="t-part"><a href="#%s">%s</a></li>'
                        % (it['id'], html.escape(it['text'])))
        elif it['kind'] == 'chapter':
            rows.append('<li class="t-chapter"><a href="#%s">%s</a></li>'
                        % (it['id'], html.escape(it['text'])))
        else:
            rows.append('<li class="t-section"><a href="#%s">%s</a></li>'
                        % (it['id'], html.escape(it['text'])))
    rows += ['</ul></nav>']
    return '\n'.join(rows)


# ----------------------------------------------------------------------
# šablóna
# ----------------------------------------------------------------------
CSS = r"""
:root{
  --ink:#1a1d21; --muted:#5b6470; --rule:#d7dce2; --accent:#0d5fa6;
  --code-bg:#f3f5f7; --note-bg:#f7f9fb;
}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{
  margin:0; padding:0; background:#e9ecef; color:var(--ink);
  font:11.5pt/1.62 "Segoe UI",-apple-system,"Helvetica Neue",Arial,sans-serif;
  text-rendering:optimizeLegibility;
}
.sheet{
  max-width:19cm; margin:0 auto; padding:2.2cm 2.1cm 2.6cm;
  background:#fff; box-shadow:0 2px 18px rgba(0,0,0,.14);
}

/* --- titulná strana --- */
.cover{text-align:center; padding:5.5cm 0 4cm}
.cover .mark{
  display:inline-block; border:2px solid var(--accent); color:var(--accent);
  font-weight:700; letter-spacing:.22em; font-size:13pt;
  padding:.45rem 1.1rem; border-radius:3px;
}
.cover h1{
  font-size:30pt; line-height:1.15; margin:1.6rem 0 .5rem;
  letter-spacing:-.01em; border:0; padding:0;
}
.cover .sub{font-size:14pt; color:var(--muted); margin:0 0 2.6rem}
.cover .meta{font-size:10pt; color:var(--muted)}
.cover .meta div{margin:.15rem 0}

/* --- nadpisy --- */
h1,h2,h3,h4{line-height:1.25; font-weight:600; page-break-after:avoid}
h1.chapter{
  font-size:20pt; margin:0 0 1.3rem; padding-bottom:.45rem;
  border-bottom:2px solid var(--accent);
}
h2{font-size:14pt; margin:1.9rem 0 .6rem; color:#17202a}
h3{font-size:12pt; margin:1.4rem 0 .4rem}
h4{font-size:11.5pt; margin:1.1rem 0 .3rem; color:var(--muted)}

/* --- oddeľovač častí --- */
.part{
  min-height:17cm; display:flex; align-items:center; justify-content:center;
  text-align:center;
}
.part h1.part-title{
  font-size:26pt; letter-spacing:.04em; color:var(--accent);
  border:0; border-top:2px solid var(--accent); border-bottom:2px solid var(--accent);
  padding:1.1rem 0; margin:0; max-width:14cm;
}

/* --- text --- */
p{margin:.65rem 0; orphans:3; widows:3}
ul,ol{margin:.6rem 0 .9rem 1.3rem; padding:0}
li{margin:.22rem 0}
li>ul,li>ol{margin:.2rem 0 .2rem 1.1rem}
strong{font-weight:650}
a{color:var(--accent); text-decoration:none}
a:hover{text-decoration:underline}
hr{border:0; border-top:1px solid var(--rule); margin:1.6rem 0}

code{
  font:10pt/1.45 "Cascadia Mono",Consolas,"DejaVu Sans Mono",monospace;
  background:var(--code-bg); padding:.08em .32em; border-radius:3px;
  white-space:nowrap;
}
pre{
  background:var(--code-bg); border:1px solid var(--rule); border-left:3px solid var(--accent);
  padding:.7rem .9rem; margin:.9rem 0; border-radius:3px;
  font:9.5pt/1.5 "Cascadia Mono",Consolas,"DejaVu Sans Mono",monospace;
  white-space:pre-wrap; word-wrap:break-word; page-break-inside:avoid;
}
pre code{background:none; padding:0; white-space:pre-wrap; font-size:inherit}

blockquote{
  margin:1rem 0; padding:.7rem 1rem; background:var(--note-bg);
  border:1px solid var(--rule); border-left:3px solid #b0bcc8; border-radius:3px;
  page-break-inside:avoid;
}
blockquote p{margin:.3rem 0}
blockquote>p:first-child strong{color:#2d3b49}

table{
  border-collapse:collapse; width:100%; margin:1rem 0; font-size:10pt;
  page-break-inside:avoid;
}
th,td{border:1px solid var(--rule); padding:.34rem .5rem; text-align:left; vertical-align:top}
th{background:#eef2f6; font-weight:650}
tbody tr:nth-child(even){background:#fafbfc}

/* --- obsah --- */
.toc ul{list-style:none; margin:0; padding:0}
.toc li{margin:.1rem 0}
.toc a{color:var(--ink); text-decoration:none}
.toc .t-part{
  margin:1.1rem 0 .35rem; font-weight:700; font-size:11pt;
  color:var(--accent); letter-spacing:.03em;
}
.toc .t-part a{color:var(--accent)}
.toc .t-chapter{margin-top:.4rem; font-weight:600}
.toc .t-section{margin-left:1.1rem; font-size:10.5pt; color:var(--muted)}
.toc .t-section a{color:var(--muted)}

.pagebreak{height:0}

/* --- lišta nad príručkou (len na obrazovke) --- */
.bar{
  position:sticky; top:0; z-index:9; background:#1f2730; color:#fff;
  padding:.5rem 1rem; font-size:10pt; display:flex; gap:1rem;
  align-items:center; justify-content:center; flex-wrap:wrap;
}
.bar b{font-weight:600}
.bar button{
  font:inherit; cursor:pointer; border:1px solid #4b5866; background:#2c3540;
  color:#fff; padding:.25rem .7rem; border-radius:3px;
}
.bar button:hover{background:#3a4552}

/* ================= TLAČ ================= */
@media print{
  @page{size:A4; margin:18mm 16mm 20mm}
  html,body{background:#fff}
  body{font-size:10.5pt}
  .sheet{max-width:none; margin:0; padding:0; box-shadow:none}
  .bar{display:none !important}
  .pagebreak{page-break-before:always; break-before:page; height:0}
  .part{min-height:0; padding:7cm 0 0; display:block}
  a{color:var(--ink); text-decoration:none}
  .toc a::after{content:""}
  h1,h2,h3{page-break-after:avoid}
  pre,table,blockquote,figure{page-break-inside:avoid}
  .cover{padding:6cm 0 0; page-break-after:always}
}
"""

JS = r"""
document.addEventListener('keydown',function(e){
  if(e.key==='p'&&(e.ctrlKey||e.metaKey)){/* necháme prehliadaču */}
});
"""

TEMPLATE = """<!DOCTYPE html>
<html lang="{lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{title} — {subtitle}</title>
<style>{css}</style>
</head>
<body>
{bar}
<div class="sheet">
{cover}
{toc}
{body}
</div>
<script>{js}</script>
</body>
</html>
"""

BAR = ('<div class="bar"><b>{title}</b>'
       '<span>Príručku vytlačíte klávesmi Ctrl+P – formát A4, zlomy strán sú '
       'pripravené.</span>'
       '<button onclick="window.print()">Vytlačiť</button></div>')


def cover_html(meta, version):
    return (
        '<section class="cover">'
        '<div class="mark">WMS</div>'
        '<h1>%s</h1>'
        '<p class="sub">%s</p>'
        '<div class="meta"><div>Verzia dokumentu %s</div>'
        '<div>Skladový systém pre PHP a MySQL</div></div>'
        '</section>'
        % (html.escape(meta['title']), html.escape(meta.get('subtitle', '')),
           html.escape(version))
    )


def version_string():
    import datetime
    return datetime.date.today().strftime('%d. %m. %Y')


# ----------------------------------------------------------------------
def build_html(with_bar=True, with_toc=True):
    meta, text = read_source()
    body = decorate(convert(text))
    items = headings(body)
    doc = TEMPLATE.format(
        lang=meta.get('lang', 'sk'),
        title=html.escape(meta['title']),
        subtitle=html.escape(meta.get('subtitle', '')),
        css=CSS,
        js=JS if with_bar else '',
        bar=BAR.format(title=html.escape(meta['title'])) if with_bar else '',
        cover=cover_html(meta, version_string()),
        toc=(toc_html(items) + '\n' + PAGEBREAK) if with_toc else '',
        body=body,
    )
    return doc, meta, items


LATEX_HEADER = r"""
\usepackage{fancyhdr}
\usepackage{xcolor}
\usepackage{titlesec}
\usepackage{enumitem}
\usepackage{fvextra}

\definecolor{wmsblue}{HTML}{0D5FA6}
\definecolor{wmsrule}{HTML}{D7DCE2}
\definecolor{wmsnote}{HTML}{F7F9FB}
\definecolor{wmscode}{HTML}{F3F5F7}
\definecolor{wmsmuted}{HTML}{5B6470}

%% ---- živé záhlavie a pätka ----
\pagestyle{fancy}
\fancyhf{}
\fancyhead[L]{\footnotesize\color{wmsmuted}\nouppercase{\leftmark}}
\fancyhead[R]{\footnotesize\color{wmsmuted}DOCSUBTITLE}
\fancyfoot[L]{\footnotesize\color{wmsmuted}DOCTITLE}
\fancyfoot[R]{\footnotesize\color{wmsmuted}Strana \thepage{} / \pageref{LastPage}}
\renewcommand{\headrulewidth}{0.4pt}
\renewcommand{\footrulewidth}{0.4pt}
\renewcommand{\headrule}{\color{wmsrule}\hrule height\headrulewidth}
\renewcommand{\footrule}{\color{wmsrule}\hrule height\footrulewidth}
\usepackage{lastpage}

%% ---- nadpisy ----
\titleformat{\section}{\color{wmsblue}\Large\bfseries}{}{0pt}{}[{\color{wmsblue}\titlerule[1.2pt]}]
\titlespacing*{\section}{0pt}{0pt}{14pt}
\titleformat{\subsection}{\large\bfseries}{}{0pt}{}
\titlespacing*{\subsection}{0pt}{16pt}{5pt}
\titleformat{\subsubsection}{\normalsize\bfseries}{}{0pt}{}

%% ---- strana oddeľujúca časti ----
\newcommand{\partpage}[1]{%
  \clearpage\thispagestyle{empty}%
  \phantomsection\addcontentsline{toc}{part}{#1}%
  \vspace*{6.5cm}%
  \begin{center}%
    \textcolor{wmsblue}{\rule{0.78\textwidth}{1.4pt}}\\[14pt]
    {\color{wmsblue}\Huge\bfseries #1}\\[16pt]
    \textcolor{wmsblue}{\rule{0.78\textwidth}{1.4pt}}%
  \end{center}%
  \clearpage}

%% ---- bloky s upozornením (blockquote) ----
\usepackage{mdframed}
\renewenvironment{quote}
  {\begin{mdframed}[backgroundcolor=wmsnote,linecolor=wmsrule,linewidth=0.4pt,
     leftline=true,rightline=true,topline=true,bottomline=true,
     innerleftmargin=9pt,innerrightmargin=9pt,innertopmargin=7pt,
     innerbottommargin=7pt,skipabove=9pt,skipbelow=9pt]}
  {\end{mdframed}}

%% ---- zalamovanie dlhých riadkov v ukážkach ----
\DefineVerbatimEnvironment{verbatim}{Verbatim}{breaklines,breakanywhere,fontsize=\small}
\fvset{breaklines=true,breakanywhere=true}

\setlist[itemize]{topsep=3pt,itemsep=1pt,parsep=0pt,leftmargin=16pt}
\setlist[enumerate]{topsep=3pt,itemsep=1pt,parsep=0pt,leftmargin=18pt}
\setlength{\parskip}{5pt}
\setlength{\emergencystretch}{3em}
\hyphenpenalty=1200
"""

LATEX_TITLEPAGE = r"""
\begin{titlepage}
\thispagestyle{empty}
\centering
\vspace*{4.2cm}
{\setlength{\fboxrule}{1.2pt}\setlength{\fboxsep}{7pt}%
 \textcolor{wmsblue}{\fbox{\textcolor{wmsblue}{\Large\bfseries\hspace{2pt}W M S\hspace{2pt}}}}}\\[1.5cm]
\textcolor{wmsblue}{\rule{0.62\textwidth}{1.2pt}}\\[14pt]
{\Huge\bfseries DOCTITLE}\\[14pt]
\textcolor{wmsblue}{\rule{0.62\textwidth}{1.2pt}}\\[0.7cm]
{\Large\color{wmsmuted} DOCSUBTITLE}
\vfill
{\color{wmsmuted}\normalsize Verzia dokumentu DOCDATE\\[4pt]
 Skladový systém pre PHP a MySQL\\[4pt] Príručka na tlač – formát A4}
\vspace*{1.5cm}
\end{titlepage}
\cleardoublepage
"""


# Značky z obrazovky skenera, ktoré bežné písmo v PDF nemá – v tlači sa
# nahradia slovom, aby v texte neostala prázdna medzera.
PDF_SYMBOLS = {
    '⌨': '[klávesnica]', '⤡': '[roh]', '☀': '[slnko]', '◐': '[polkruh]',
    '📷': '[fotoaparát]', '✕': '×', '✓': 'OK', '✗': '×', '☰': '[menu]',
}


def latex_source(text):
    """Pripraví markdown pre LaTeX: zlomy strán a strany oddeľujúce časti."""
    for a, b in PDF_SYMBOLS.items():
        text = text.replace(a, b)
    out = []
    for line in text.split('\n'):
        if line.strip() == MARKER:
            continue                      # zlomy doplníme sami
        m = re.match(r'^#\s+(.*)$', line)
        if m:
            title = m.group(1).strip()
            if is_part(title):
                out += ['', r'\partpage{%s}' % tex_escape(title), '']
                continue
            out += ['', r'\newpage', '', line]
            continue
        out.append(line)
    return '\n'.join(out)


def tex_escape(s):
    for a, b in (('\\', r'\textbackslash{}'), ('&', r'\&'), ('%', r'\%'),
                 ('$', r'\$'), ('#', r'\#'), ('_', r'\_'),
                 ('{', r'\{'), ('}', r'\}'), ('~', r'\textasciitilde{}'),
                 ('^', r'\textasciicircum{}')):
        s = s.replace(a, b)
    return s


def latex_template():
    """
    Vlastná kópia šablóny pandocu. Jediná zmena: vynecháme balíčky, ktoré
    v danej inštalácii TeXu nie sú (na menších serveroch chýba napr. lmodern).
    """
    os.makedirs(TMP_DIR, exist_ok=True)
    path = os.path.join(TMP_DIR, 'prirucka-template.latex')
    tpl = subprocess.run(['pandoc', '-D', 'latex'],
                         capture_output=True, text=True).stdout
    for pkg in ('lmodern',):
        if subprocess.run(['kpsewhich', pkg + '.sty'],
                          capture_output=True).returncode != 0:
            tpl = tpl.replace('\\usepackage{%s}' % pkg, '')
    with open(path, 'w', encoding='utf-8') as fh:
        fh.write(tpl)
    return path


def build_pdf_latex(meta):
    """PDF cez pandoc a xelatex – s obsahom, číslovaním strán a záhlavím."""
    if not (shutil.which('pandoc') and shutil.which('xelatex')):
        return False

    os.makedirs(TMP_DIR, exist_ok=True)
    _, text = read_source()

    subst = {
        'DOCTITLE': tex_escape(meta['title']),
        'DOCSUBTITLE': tex_escape(meta.get('subtitle', '')),
        'DOCDATE': tex_escape(version_string()),
    }

    def fill(tpl):
        for k, v in subst.items():
            tpl = tpl.replace(k, v)
        return tpl

    hdr = os.path.join(TMP_DIR, 'prirucka-header.tex')
    pre = os.path.join(TMP_DIR, 'prirucka-title.tex')
    body = os.path.join(TMP_DIR, 'prirucka-body.md')
    for path, data in ((hdr, fill(LATEX_HEADER)), (pre, fill(LATEX_TITLEPAGE)),
                       (body, latex_source(text))):
        with open(path, 'w', encoding='utf-8') as fh:
            fh.write(data)

    cmd = [
        'pandoc', body, '-o', OUT_PDF,
        '--from', 'markdown+smart+raw_tex', '--pdf-engine', 'xelatex',
        '--toc', '--toc-depth=2',
        '--include-in-header', hdr, '--include-before-body', pre,
        '--template', latex_template(),
        '-V', 'documentclass=article', '-V', 'fontsize=11pt',
        '-V', 'geometry:a4paper,top=22mm,bottom=22mm,left=20mm,right=20mm,'
              'headsep=7mm,footskip=12mm',
        '-V', 'linkcolor=wmsblue', '-V', 'urlcolor=wmsblue',
        '-V', 'toccolor=black', '-V', 'colorlinks=true',
        '-V', 'lang=sk',
        '--variable', 'secnumdepth=0',
    ]
    res = subprocess.run(cmd, capture_output=True, text=True, cwd=ROOT)
    if res.returncode != 0 or not os.path.exists(OUT_PDF):
        sys.stderr.write((res.stderr or '')[-2500:] + '\n')
        return False
    return True


def build_pdf(meta):
    if build_pdf_latex(meta):
        return True
    sys.stderr.write('  PDF cez xelatex sa nepodarilo – skúšam wkhtmltopdf\n')

    if not shutil.which('wkhtmltopdf'):
        sys.stderr.write('  wkhtmltopdf nenájdený – PDF sa nevytvorí\n')
        return False

    os.makedirs(TMP_DIR, exist_ok=True)
    tmp = os.path.join(TMP_DIR, 'prirucka-print.html')
    doc, _, _ = build_html(with_bar=False, with_toc=False)
    with open(tmp, 'w', encoding='utf-8') as fh:
        fh.write(doc)

    base = ['wkhtmltopdf', '--quiet', '--enable-local-file-access',
            '--page-size', 'A4', '--encoding', 'utf-8',
            '--margin-top', '20mm', '--margin-bottom', '20mm',
            '--margin-left', '16mm', '--margin-right', '16mm']

    # niektoré zostavenia wkhtmltopdf nepodporujú pätku ani obsah
    rich = base + [
        '--footer-font-size', '8', '--footer-spacing', '7',
        '--footer-left', meta['title'],
        '--footer-right', 'Strana [page] / [toPage]',
        '--header-font-size', '8', '--header-spacing', '6',
        '--header-right', meta.get('subtitle', ''),
        '--print-media-type', 'toc', tmp, OUT_PDF,
    ]
    for cmd in (rich, base + [tmp, OUT_PDF]):
        res = subprocess.run(cmd, capture_output=True, text=True)
        if res.returncode == 0 and os.path.exists(OUT_PDF):
            return True
    sys.stderr.write((res.stderr or '') + '\n  PDF sa nepodarilo vytvoriť\n')
    return False




# ----------------------------------------------------------------------
# príručka ako stránka v aplikácii
# ----------------------------------------------------------------------
WEB_CSS = r"""/* Vzhľad príručky v aplikácii – generuje tools/build_docs.py */
.mn{display:grid; grid-template-columns:268px minmax(0,1fr); gap:28px; align-items:start;
  font-family:"Segoe UI",-apple-system,"Helvetica Neue",Arial,sans-serif}
.mn a{color:#0d5fa6; text-decoration:none}
.mn a:hover{text-decoration:underline}

/* ---- obsah nabok ---- */
.mn-side{position:sticky; top:12px; max-height:calc(100vh - 90px); display:flex;
  flex-direction:column; background:#fff; border:1px solid #dde2e8; border-radius:6px}
.mn-find{padding:8px; border-bottom:1px solid #e6eaef}
.mn-find input{width:100%; font-size:.86rem; padding:.3rem .55rem;
  border:1px solid #ced4da; border-radius:4px}
.mn-toc{overflow:auto; padding:6px 4px 10px}
.mn-toc ul{list-style:none; margin:0; padding:0}
.mn-toc li a{display:block; padding:.2rem .6rem; border-radius:4px;
  color:#33404d; font-size:.84rem; line-height:1.35}
.mn-toc li a:hover{background:#eef3f8; text-decoration:none}
.mn-toc li a.on{background:#0d5fa6; color:#fff}
.mn-toc .t-part a{margin-top:.55rem; color:#0d5fa6; font-weight:700;
  font-size:.74rem; letter-spacing:.05em; text-transform:uppercase}
.mn-toc .t-chapter a{font-weight:600; color:#1a1d21}
.mn-toc .t-section a{padding-left:1.4rem; color:#5b6470; font-size:.81rem}
.mn-toc li.hid{display:none}

/* ---- text ---- */
.mn-doc{background:#fff; border:1px solid #dde2e8; border-radius:6px;
  padding:26px 34px 40px; font-size:.94rem; line-height:1.65; color:#1a1d21;
  max-width:60rem}
.mn-doc h1{font-size:1.5rem; font-weight:600; margin:0 0 1rem;
  padding-bottom:.4rem; border-bottom:2px solid #0d5fa6; scroll-margin-top:16px}
.mn-doc h1+h1{margin-top:0}
.mn-doc .part-sep{font-size:.78rem; letter-spacing:.09em; color:#0d5fa6;
  border:0; border-top:2px solid #0d5fa6; padding:.7rem 0 0; margin:2.6rem 0 1.2rem;
  text-transform:uppercase; font-weight:700}
.mn-doc h2{font-size:1.12rem; font-weight:600; margin:1.8rem 0 .5rem; scroll-margin-top:16px}
.mn-doc h3{font-size:1rem; font-weight:600; margin:1.3rem 0 .35rem}
.mn-doc p{margin:.6rem 0}
.mn-doc ul,.mn-doc ol{margin:.5rem 0 .8rem 1.3rem; padding:0}
.mn-doc li{margin:.18rem 0}
.mn-doc code{font-family:Consolas,"DejaVu Sans Mono",monospace; font-size:.85em;
  background:#f3f5f7; padding:.08em .32em; border-radius:3px}
.mn-doc pre{background:#f3f5f7; border:1px solid #dde2e8; border-left:3px solid #0d5fa6;
  padding:.65rem .85rem; margin:.85rem 0; border-radius:3px; overflow:auto;
  font-family:Consolas,"DejaVu Sans Mono",monospace; font-size:.82rem; line-height:1.5}
.mn-doc pre code{background:none; padding:0; font-size:inherit}
.mn-doc blockquote{margin:.9rem 0; padding:.65rem .9rem; background:#f7f9fb;
  border:1px solid #dde2e8; border-left:3px solid #b0bcc8; border-radius:3px}
.mn-doc blockquote p{margin:.25rem 0}
.mn-doc table{border-collapse:collapse; width:100%; margin:.9rem 0; font-size:.86rem}
.mn-doc th,.mn-doc td{border:1px solid #dde2e8; padding:.32rem .5rem; vertical-align:top}
.mn-doc th{background:#eef2f6; font-weight:600; text-align:left}
.mn-doc .pagebreak{height:0}
.mn-doc .part{display:contents}

@media (max-width:991px){
  .mn{grid-template-columns:minmax(0,1fr)}
  .mn-side{position:static; max-height:320px}
  .mn-doc{padding:18px 16px 30px}
}

/* ---- tlač priamo zo stránky ---- */
@media print{
  @page{size:A4; margin:16mm 14mm 18mm}
  .hx-header,.hx-sidebar,.mn-side,.mn-noprint,header,footer,nav{display:none !important}
  .hx-body,.hx-content,.container,.container-fluid{display:block !important;
    margin:0 !important; padding:0 !important; max-width:none !important}
  .mn{display:block}
  .mn-doc{border:0; padding:0; max-width:none; font-size:10.5pt}
  .mn-doc .pagebreak{page-break-before:always}
  .mn-doc h1,.mn-doc h2,.mn-doc h3{page-break-after:avoid}
  .mn-doc pre,.mn-doc table,.mn-doc blockquote{page-break-inside:avoid}
  a{color:#000 !important; text-decoration:none}
}
"""


def decorate_web(body):
    """To isté ako decorate(), ale časti sú len medzinadpis, nie celá strana."""
    def repl(m):
        txt = strip_tags(m.group(2)).strip()
        cls = 'part-sep' if is_part(txt) else 'chapter'
        lead = '' if is_part(txt) else PAGEBREAK
        return '%s<h1 id="%s" class="%s">%s</h1>' % (lead, m.group(1), cls, m.group(2))

    body = re.sub(r'<h1\s+id="([^"]+)"[^>]*>(.*?)</h1>', repl, body, flags=re.S)
    body = body.replace('<p>%s</p>' % MARKER, '').replace(MARKER, '')
    body = re.sub(r'(%s\s*)+' % re.escape(PAGEBREAK), PAGEBREAK + '\n', body)
    body = body.lstrip()
    if body.startswith(PAGEBREAK):
        body = body[len(PAGEBREAK):].lstrip()
    return body


def web_toc(items):
    rows = ['<nav class="mn-toc"><ul>']
    for it in items:
        rows.append('<li class="t-%s"><a href="#%s">%s</a></li>'
                    % (it['kind'], it['id'], html.escape(it['text'])))
    rows.append('</ul></nav>')
    return '\n'.join(rows)


def build_web():
    """Fragment, ktorý vloží pages/prirucka.php do vzhľadu aplikácie."""
    meta, text = read_source()
    body = decorate_web(convert(text))
    items = headings(body)

    frag = (
        '<!-- Generované tools/build_docs.py – ručné úpravy sa prepíšu. -->\n'
        '<div class="mn" id="mn">\n'
        '<aside class="mn-side mn-noprint">\n'
        '<div class="mn-find"><input type="search" id="mnFind" '
        'placeholder="Hľadať v obsahu…" autocomplete="off"></div>\n'
        + web_toc(items) + '\n</aside>\n'
        '<article class="mn-doc" id="mnDoc">\n' + body + '\n</article>\n</div>\n'
    )
    with open(OUT_WEB, 'w', encoding='utf-8') as fh:
        fh.write(frag)
    os.makedirs(os.path.dirname(OUT_WEBCSS), exist_ok=True)
    with open(OUT_WEBCSS, 'w', encoding='utf-8') as fh:
        fh.write(WEB_CSS)
    return items


def main():
    only_html = '--html' in sys.argv
    print('Zostavujem príručku z docs/prirucka.md')

    doc, meta, items = build_html()
    with open(OUT_HTML, 'w', encoding='utf-8') as fh:
        fh.write(doc)
    parts = sum(1 for i in items if i['kind'] == 'part')
    chaps = sum(1 for i in items if i['kind'] == 'chapter')
    secs = sum(1 for i in items if i['kind'] == 'section')
    print('  docs/prirucka.html  %d kB  (%d častí, %d kapitol, %d podkapitol)'
          % (os.path.getsize(OUT_HTML) // 1024, parts, chaps, secs))

    build_web()
    print('  docs/prirucka-web.html  %d kB  (stránka Príručka v aplikácii)'
          % (os.path.getsize(OUT_WEB) // 1024))

    if not only_html:
        if build_pdf(meta):
            print('  docs/prirucka.pdf   %d kB' % (os.path.getsize(OUT_PDF) // 1024))

    print('Hotovo. Príručka je v aplikácii v menu Príručka, '
          'tlačí sa klávesmi Ctrl+P (A4).')


if __name__ == '__main__':
    main()
