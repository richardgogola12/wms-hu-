/* =====================================================================
   MRIEŽKA – triedenie, filtre, výber stĺpcov, zoskupovanie

   Mriežka je to, v čom používateľ strávi väčšinu času, preto
   vie viac než len zobraziť riadky. Toto rozšírenie dorobí to isté
   nad každou tabuľkou `.hx-grid` v systéme – stránky sa nemuseli meniť.

   Čo pribudne:
     · kliknutie na hlavičku zoradí (druhé kliknutie obráti poradie)
     · riadok filtrov pod hlavičkou, filtruje počas písania
     · výber zobrazených stĺpcov (pravé tlačidlo na hlavičke)
     · zoskupovanie podľa stĺpca ťahaním hlavičky do pásu nad mriežkou
     · pravé tlačidlo nad riadkom otvorí jeho akcie
     · počet zobrazených záznamov sa priebežne prepočítava

   Nastavenie stĺpcov a zoskupenia si pamätá prehliadač pre každú
   obrazovku zvlášť, takže sa po návrate nemusí nastavovať znova.
   Súhrnné riadky sú v <tfoot> a nefiltrujú ani nezoraďujú sa.
   ===================================================================== */
(function () {
  'use strict';

  var LS = 'hxGrid:';

  /* Nastavenie mriežky – ktoré stĺpce vidieť, podľa čoho triediť,
     zoskupenie – patrí na server, nie do prehliadača. Človek si ho
     nastaví raz a má ho aj na inom počítači, aj po preinštalovaní,
     a je v zálohe databázy.
     Stránka ho dostane už pri vykreslení (window.HX_GRID_STATE), takže
     sa na začiatku nečaká na žiadny dotaz. Zápis ide na server bokom
     a localStorage slúži ako záloha, keď server nie je po ruke. */
  var SRV = window.HX_GRID_STATE || {};
  var srvDirty = {};
  var srvTimer = null;

  function store(key, val) {
    SRV[key] = val;
    try { localStorage.setItem(LS + key, JSON.stringify(val)); } catch (e) { /* súkromné okno */ }
    srvDirty[key] = val;
    clearTimeout(srvTimer);
    srvTimer = setTimeout(flushState, 400);   // nech sa pri ťahaní neposiela každý krok
  }

  function load(key, dflt) {
    if (Object.prototype.hasOwnProperty.call(SRV, key)) {
      return SRV[key] === null ? dflt : SRV[key];
    }
    try {
      var v = localStorage.getItem(LS + key);
      return v === null ? dflt : JSON.parse(v);
    } catch (e) { return dflt; }
  }

  function flushState() {
    var payload = srvDirty;
    srvDirty = {};
    if (!Object.keys(payload).length) { return; }
    var m = document.querySelector('meta[name="csrf"]');
    if (!m) { return; }
    var body = new URLSearchParams();
    body.set('csrf', m.getAttribute('content'));
    body.set('state', JSON.stringify(payload));
    fetch('index.php?p=api&act=gridstate', { method: 'POST', body: body })
      .catch(function () { /* zostáva aspoň v prehliadači */ });
  }

  /* Pri odchode zo stránky dopošleme, čo sa nestihlo. */
  window.addEventListener('pagehide', flushState);

  /* Text od používateľa alebo zo servera nikdy nevkladáme do stránky
     tak, ako prišiel – mohol by v sebe mať značky. */
  function esc(t) {
    return String(t).replace(/[&<>"']/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
    });
  }

  /* Umiestni ponuku tak, aby sa celá zmestila do okna. */
  function place(el, x, y) {
    var w = el.offsetWidth, h = el.offsetHeight;
    el.style.left = Math.max(8, Math.min(x, window.innerWidth - w - 8)) + 'px';
    el.style.top  = Math.max(8, Math.min(y, window.innerHeight - h - 8)) + 'px';
    el.addEventListener('click', function (e) { e.stopPropagation(); });
  }

  /* Krátka hláška dole pri stavovom riadku – napríklad keď používateľ
     stlačí Oprava a nemá označený riadok. */
  var hintBox = null, hintTmr = null;
  function hint(txt) {
    if (!hintBox) {
      hintBox = document.createElement('div');
      hintBox.className = 'hx-gx-hint';
      hintBox.setAttribute('role', 'status');
      document.body.appendChild(hintBox);
    }
    hintBox.textContent = txt;
    hintBox.classList.add('on');
    clearTimeout(hintTmr);
    hintTmr = setTimeout(function () { hintBox.classList.remove('on'); }, 3000);
  }

  /* text bunky bez diakritiky a bez medzier navyše – na porovnávanie */
  function plain(td) {
    var t = (td.textContent || '').replace(/ /g, ' ').trim();
    return t;
  }
  function fold(s) {
    return s.toLowerCase()
      .replace(/[áä]/g, 'a').replace(/[č]/g, 'c').replace(/[ď]/g, 'd')
      .replace(/[é]/g, 'e').replace(/[íĺľ]/g, 'i').replace(/[ňń]/g, 'n')
      .replace(/[óô]/g, 'o').replace(/[ŕř]/g, 'r').replace(/[š]/g, 's')
      .replace(/[ť]/g, 't').replace(/[úů]/g, 'u').replace(/[ý]/g, 'y')
      .replace(/[ž]/g, 'z');
  }

  /* hodnota na triedenie: číslo, dátum alebo text */
  function sortVal(txt) {
    var t = txt.trim();
    if (t === '' || t === '—' || t === '-') { return { n: null, s: '' }; }
    var d = t.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})/);
    if (d) {
      return { n: Number(d[3]) * 10000 + Number(d[2]) * 100 + Number(d[1]), s: t };
    }
    var iso = t.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (iso) {
      return { n: Number(iso[1]) * 10000 + Number(iso[2]) * 100 + Number(iso[3]), s: t };
    }
    var num = t.replace(/\s/g, '').replace(/ /g, '').replace(',', '.').replace(/[^\d.\-]/g, '');
    if (num !== '' && num !== '-' && !isNaN(Number(num)) && /\d/.test(t)) {
      return { n: Number(num), s: t };
    }
    return { n: null, s: fold(t) };
  }

  /* Spôsoby porovnania v riadku filtrov – rovnaká zostava na každej obrazovke.
     Prvý je predvolený, pretože používateľ najčastejšie píše začiatok
     kódu alebo názvu. */
  var OPS = [
    ['contains', 'obsahuje',              'magnifying-glass'],
    ['begins',   'začína na',             'angles-right'],
    ['ends',     'končí na',              'angles-left'],
    ['eq',       'sa rovná',              'equals'],
    ['ne',       'nerovná sa',            'not-equal'],
    ['gt',       'je väčšie ako',         'greater-than'],
    ['ge',       'je väčšie alebo rovné', 'greater-than-equal'],
    ['lt',       'je menšie ako',         'less-than'],
    ['le',       'je menšie alebo rovné', 'less-than-equal'],
    ['empty',    'je prázdne',            'ban'],
    ['full',     'nie je prázdne',        'circle-check']
  ];

  /* Vyhodnotí jednu podmienku nad textom bunky.
     Pri číselných a dátumových porovnaniach sa obe strany prevedú na
     číslo, takže „je väčšie ako 100" funguje aj na „1 250,00 €". */
  function match(cell, op, q) {
    if (op === 'empty') { return cell === '' || cell === '—' || cell === '-'; }
    if (op === 'full')  { return !(cell === '' || cell === '—' || cell === '-'); }
    if (q === '') { return true; }

    if (op === 'gt' || op === 'ge' || op === 'lt' || op === 'le') {
      var a = sortVal(cell), b = sortVal(q);
      if (a.n === null || b.n === null) { return false; }
      if (op === 'gt') { return a.n >  b.n; }
      if (op === 'ge') { return a.n >= b.n; }
      if (op === 'lt') { return a.n <  b.n; }
      return a.n <= b.n;
    }

    var c = fold(cell), v = fold(q);
    if (op === 'contains') { return c.indexOf(v) !== -1; }
    if (op === 'eq')       { return c === v; }
    if (op === 'ne')       { return c !== v; }
    if (op === 'ends')     { return c.length >= v.length && c.slice(-v.length) === v; }
    return c.indexOf(v) === 0;   /* begins */
  }

  function cmp(a, b) {
    if (a.n !== null && b.n !== null) { return a.n - b.n; }
    if (a.n !== null) { return -1; }
    if (b.n !== null) { return 1; }
    return a.s < b.s ? -1 : (a.s > b.s ? 1 : 0);
  }

  /* ------------------------------------------------------------------ */
  function enhance(table, idx) {
    var thead = table.tHead;
    var tbody = table.tBodies[0];
    if (!thead || !tbody || !thead.rows.length) { return; }

    /* Mriežka filtrovaná na serveri má v hlavičke tri riadky: názvy,
       operátory a hodnoty. Názvy sú ten prvý. Pri klientskej mriežke
       je riadok len jeden. */
    var serverSide = table.getAttribute('data-server-filter') === '1';
    var headRow = serverSide ? thead.rows[0] : thead.rows[thead.rows.length - 1];
    var ths = Array.prototype.slice.call(headRow.cells);
    if (ths.length < 2) { return; }

    /* riadky, ktoré sa dajú triediť a filtrovať */
    var rows = Array.prototype.slice.call(tbody.rows).filter(function (r) {
      return !r.hasAttribute('data-nogrid') && r.cells.length === ths.length;
    });
    if (!rows.length) { return; }

    var key = (document.body.getAttribute('data-page') || location.search) + ':' + idx;
    var state = {
      sort: load(key + ':sort', null),
      hidden: load(key + ':hidden', []),
      group: load(key + ':group', null),
      ops: load(key + ':ops', {}),
      filters: {},
      sel: -1
    };

    var wrap = table.closest('.hx-grid-wrap') || table.parentNode;
    var host = document.createElement('div');
    host.className = 'hx-gx';
    wrap.parentNode.insertBefore(host, wrap);

    /* ---------- pás na zoskupovanie ---------- */
    var bar = document.createElement('div');
    bar.className = 'hx-gx-group';
    host.appendChild(bar);

    function drawBar() {
      if (state.group === null) {
        /* Prázdny pás sa ukáže až pri ťahaní hlavičky – inak len zaberá miesto. */
        bar.innerHTML = '<span class="ph">Pustite sem stĺpec – riadky sa podľa neho zoskupia</span>';
        bar.classList.remove('has');
      } else {
        bar.classList.add('has');
        bar.innerHTML = '';
        var chip = document.createElement('span');
        chip.className = 'chip';
        chip.innerHTML = '<i class="fa-solid fa-layer-group"></i> '
          + esc(plain(ths[state.group])) + ' <b title="Zrušiť zoskupenie">&times;</b>';
        chip.querySelector('b').addEventListener('click', function () {
          state.group = null;
          store(key + ':group', null);
          apply();
        });
        bar.appendChild(chip);
      }
    }

    bar.addEventListener('dragover', function (e) { e.preventDefault(); bar.classList.add('over'); });
    bar.addEventListener('dragleave', function () { bar.classList.remove('over'); });
    bar.addEventListener('drop', function (e) {
      e.preventDefault();
      bar.classList.remove('over');
      var i = parseInt(e.dataTransfer.getData('text/plain'), 10);
      if (!isNaN(i)) {
        state.group = i;
        store(key + ':group', i);
        apply();
      }
    });

    /* ---------- hlavičky: triedenie, ťahanie, výber stĺpcov ---------- */
    ths.forEach(function (th, i) {
      th.classList.add('hx-gx-th');
      th.setAttribute('draggable', 'true');
      th.addEventListener('dragstart', function (e) {
        e.dataTransfer.setData('text/plain', String(i));
        bar.classList.add('drag');
      });
      th.addEventListener('dragend', function () { bar.classList.remove('drag'); });
      th.addEventListener('click', function (e) {
        if (e.target.closest('input, select')) { return; }
        if (th.classList.contains('hx-gx-noflt')) { return; }
        var dir = (state.sort && state.sort.col === i && state.sort.dir === 'asc') ? 'desc' : 'asc';
        state.sort = { col: i, dir: dir };
        store(key + ':sort', state.sort);
        store(key + ':touched', true);
        apply();
      });
      th.addEventListener('contextmenu', function (e) {
        e.preventDefault();
        columnMenu(e.clientX, e.clientY);
      });
    });

    /* ---------- filtre: riadok operátorov + riadok hodnôt ----------
       Nad každým stĺpcom je voľba, ako sa má hodnota porovnávať,
       a pod ňu políčko na hodnotu.

       Keď mriežka filtruje na serveri, oba riadky už v hlavičke sú –
       vykreslila ich šablóna a obsluhuje gridfilter.js. Stavať tu
       druhé by znamenalo filtrovať len načítanú stranu, čiže klamať. */
    var oRow, fRow;
    if (serverSide) {
      oRow = thead.querySelector('tr.hx-gx-ops') || document.createElement('tr');
      fRow = thead.querySelector('tr.hx-gx-filters') || document.createElement('tr');
    } else {
    var oRowNew = document.createElement('tr');
    oRowNew.className = 'hx-gx-ops';
    var fRowNew = document.createElement('tr');
    fRowNew.className = 'hx-gx-filters';
    oRow = oRowNew;
    fRow = fRowNew;

    /* Stĺpec s tlačidlami sa nefiltruje – nie je v ňom čo porovnávať.
       Spoznáme ho podľa toho, že v riadkoch nie je nič iné ako odkazy. */
    function isActionCol(i) {
      if (ths[i].classList.contains('hx-gx-noflt')) { return true; }   // stránka to povedala sama
      var name = fold(plain(ths[i]));
      if (name === 'akcie' || name === 'akcia') { return true; }
      if (name !== '') { return false; }
      return rows.every(function (r) {
        var c = r.cells[i];
        return plain(c) === '' || c.querySelector('a, button') !== null;
      });
    }

    ths.forEach(function (th, i) {
      if (isActionCol(i)) {
        th.classList.add('hx-gx-noflt');
        oRow.appendChild(document.createElement('th'));
        fRow.appendChild(document.createElement('th'));
        return;
      }
      /* voľba operátora */
      var oth = document.createElement('th');
      var sel = document.createElement('select');
      sel.className = 'hx-gx-op';
      sel.setAttribute('aria-label', 'Spôsob porovnania v stĺpci ' + plain(th));
      OPS.forEach(function (o) {
        var op = document.createElement('option');
        op.value = o[0];
        op.textContent = o[1];
        op.setAttribute('data-icon', o[2]);
        sel.appendChild(op);
      });
      /* Predvolene „obsahuje" – človek väčšinou hľadá kus textu, nie
         presný začiatok. */
      sel.value = state.ops[i] || 'contains';
      /* V úzkych stĺpcoch sa text do políčka nezmestí – celé znenie
         ukáže bublina pri prejdení myšou. */
      var opTitle = function () {
        sel.title = plain(th) + ' – ' + sel.options[sel.selectedIndex].text;
      };
      opTitle();
      sel.addEventListener('change', function () {
        opTitle();
        state.ops[i] = sel.value;
        store(key + ':ops', state.ops);
        inp.disabled = (sel.value === 'empty' || sel.value === 'full');
        apply();
      });
      oth.appendChild(sel);
      oRow.appendChild(oth);
      /* Rovnaké tlačidlo s ikonou ako na serverových mriežkach. */
      if (window.hxOpButtons) {
        window.hxOpButtons(sel, function () {
          state.ops[i] = sel.value;
          store(key + ':ops', state.ops);
          store(key + ':touched', true);
          apply();
        });
      }

      /* hodnota */
      var fth = document.createElement('th');
      var inp = document.createElement('input');
      inp.type = 'search';
      inp.className = 'hx-gx-f';
      inp.setAttribute('aria-label', 'Filter stĺpca ' + plain(th));
      inp.disabled = (sel.value === 'empty' || sel.value === 'full');
      inp.addEventListener('input', function () {
        state.filters[i] = inp.value.trim();
        apply();
      });
      fth.appendChild(inp);
      fRow.appendChild(fth);
    });
    thead.appendChild(oRow);
    thead.appendChild(fRow);
    }   /* koniec klientskej vetvy filtrov */

    /* Riadky filtrov sú predvolene skryté – zoznam má byť na prvý pohľad
       čistý. Ukážu sa tlačidlom Filter alebo Hľadať (aj Ctrl+F), a sami,
       keď je nejaký filter práve zadaný (napr. po návrate zo servera).
       Kto ich chce mať stále, tomu to prehliadač zapamätá. */
    (function () {
      var active = Array.prototype.some.call(fRow.querySelectorAll('input, select'), function (el) {
        return el.type !== 'hidden' && el.value && el.value.trim() !== '';
      }) || Object.keys(state.ops).some(function (k) { return state.ops[k] && state.ops[k] !== 'contains'; });
      var keep = false;
      try { keep = localStorage.getItem('hxFiltersOn') === '1'; } catch (e) { /* nevadí */ }
      if (!active && !keep) {
        oRow.classList.add('hidden');
        fRow.classList.add('hidden');
      }
    }());

    /* ---------- výber stĺpcov ---------- */
    var menu = null;
    function closeMenu() {
      if (menu && menu.parentNode) { menu.parentNode.removeChild(menu); }
      menu = null;
    }
    document.addEventListener('click', closeMenu);
    document.addEventListener('scroll', closeMenu, true);

    function columnMenu(x, y) {
      closeMenu();
      menu = document.createElement('div');
      menu.className = 'hx-gx-menu';
      menu.innerHTML = '<div class="hd">Zobrazené stĺpce</div>';
      ths.forEach(function (th, i) {
        var lab = document.createElement('label');
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.checked = state.hidden.indexOf(i) === -1;
        cb.addEventListener('change', function () {
          var p = state.hidden.indexOf(i);
          if (cb.checked && p !== -1) { state.hidden.splice(p, 1); }
          if (!cb.checked && p === -1) { state.hidden.push(i); }
          store(key + ':hidden', state.hidden);
          store(key + ':touched', true);
          apply();
        });
        lab.appendChild(cb);
        lab.appendChild(document.createTextNode(' ' + (plain(th) || 'stĺpec ' + (i + 1))));
        menu.appendChild(lab);
      });
      var all = document.createElement('button');
      all.type = 'button';
      all.className = 'all';
      all.textContent = 'Zobraziť všetky';
      all.addEventListener('click', function () {
        state.hidden = [];
        store(key + ':hidden', []);
        apply();
        closeMenu();
      });
      menu.appendChild(all);
      document.body.appendChild(menu);
      place(menu, x, y);
    }

    /* ---------- označený riadok ----------
       Pás kariet potrebuje vedieť, s ktorým riadkom má pracovať, keď
       používateľ stlačí Oprava alebo Zrušiť. Riadok sa označí kliknutím,
       šípkami hore/dole sa posúva a Enter otvorí jeho opravu. */
    function select(i, scroll) {
      if (i < 0 || i >= rows.length) { return; }
      rows.forEach(function (r) { r.classList.remove('hx-gx-sel'); });
      state.sel = i;
      rows[i].classList.add('hx-gx-sel');
      renderDetail();
      if (scroll) {
        rows[i].scrollIntoView({ block: 'nearest' });
      }
    }

    /** Označený riadok, alebo jediný zobrazený, ak je mriežka o jednom. */
    function selRow() {
      if (state.sel >= 0 && rows[state.sel] && rows[state.sel].style.display !== 'none') {
        return rows[state.sel];
      }
      var vis = rows.filter(function (r) { return r.style.display !== 'none'; });
      return vis.length === 1 ? vis[0] : null;
    }

    /** Nájde v riadku odkaz na opravu alebo na zrušenie záznamu. */
    function rowLink(r, kind) {
      var yes = kind === 'delete'
        ? /zmaz|zruš|zrus|vymaz|odstrán|odstran/i
        : /oprav|uprav|detail|otvor|zobraz|karta|editov/i;
      var all = Array.prototype.slice.call(
        r.querySelectorAll('a[href], button[type="submit"]'));
      var hit = null;
      all.forEach(function (a) {
        var t = (a.getAttribute('title') || '') + ' ' + (a.textContent || '')
              + ' ' + (a.className || '');
        var ic = a.querySelector('i');
        if (ic) { t += ' ' + ic.className; }
        if (!hit && yes.test(t)) { hit = a; }
      });
      if (hit) { return hit; }
      /* Nič pomenované – pri oprave zober prvý odkaz riadku, pri mazaní nič:
         kliknúť naslepo na niečo, čo môže zmazať záznam, sa nesmie. */
      if (kind === 'delete') { return null; }
      return all.filter(function (a) { return a.tagName === 'A'; })[0] || null;
    }

    rows.forEach(function (r, i) {
      r.classList.add('hx-gx-row');
      r.addEventListener('click', function (e) {
        if (e.target.closest('a, button, input, select, label')) { return; }
        select(i, false);
      });
      r.addEventListener('dblclick', function (e) {
        if (e.target.closest('a, button, input, select, label')) { return; }
        var a = rowLink(r, 'edit');
        if (a) { a.click(); }
      });
    });

    table.addEventListener('keydown', function (e) {
      if (e.target.closest('input, select, textarea')) { return; }
      var vis = rows.filter(function (r) { return r.style.display !== 'none'; });
      if (!vis.length) { return; }
      var at = vis.indexOf(rows[state.sel]);
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        select(rows.indexOf(vis[Math.min(at + 1, vis.length - 1)]), true);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        select(rows.indexOf(vis[Math.max(at - 1, 0)]), true);
      } else if (e.key === 'Enter') {
        var r = selRow();
        if (r) {
          var a = rowLink(r, 'edit');
          if (a) { e.preventDefault(); a.click(); }
        }
      }
    });
    table.setAttribute('tabindex', '0');

    /* ---------- akcie riadku pravým tlačidlom ---------- */
    rows.forEach(function (r, ri) {
      r.addEventListener('contextmenu', function (e) {
        select(ri, false);
        var links = r.querySelectorAll('a[href], button[type="submit"]');
        if (!links.length) { return; }
        e.preventDefault();
        closeMenu();
        menu = document.createElement('div');
        menu.className = 'hx-gx-menu actions';
        menu.innerHTML = '<div class="hd">Akcie riadku</div>';
        Array.prototype.forEach.call(links, function (a) {
          var it = document.createElement('button');
          it.type = 'button';
          var ic = a.querySelector('i');
          var txt = (a.getAttribute('title') || a.textContent || '').trim();
          it.innerHTML = (ic ? '<i class="' + esc(ic.className) + '"></i> ' : '')
            + esc(txt || 'Otvoriť');
          it.addEventListener('click', function () { closeMenu(); a.click(); });
          menu.appendChild(it);
        });
        document.body.appendChild(menu);
        place(menu, e.clientX, e.clientY);
      });
    });

    /* ---------- počítadlo ----------
       Stránka si svoj počet vypisuje sama (stránkovanie zo servera),
       preto ho nedubľujeme – len ho prepíšeme pri filtrovaní. */
    var pager = wrap.parentNode.querySelector('.hx-pager span');
    var count = null;
    if (!pager) {
        count = document.createElement('div');
        count.className = 'hx-gx-count';
        wrap.parentNode.insertBefore(count, wrap.nextSibling);
    }

    /* ---------- prekreslenie ---------- */
    function apply() {
      /* Filtre. Pri serverovej mriežke je `state.filters` vždy prázdne,
         takže sa tu nič neodfiltruje – riadky prišli už prefiltrované. */
      var shown = rows.filter(function (r) {
        for (var i in state.filters) {
          var op = state.ops[i] || 'contains';
          var q  = state.filters[i];
          if (!q && op !== 'empty' && op !== 'full') { continue; }
          if (!match(plain(r.cells[i]), op, q)) { return false; }
        }
        for (var j in state.ops) {
          if (state.ops[j] === 'empty' || state.ops[j] === 'full') {
            if (!match(plain(r.cells[j]), state.ops[j], '')) { return false; }
          }
        }
        return true;
      });

      /* triedenie */
      if (state.sort) {
        var c = state.sort.col, sgn = state.sort.dir === 'desc' ? -1 : 1;
        shown.sort(function (a, b) {
          return sgn * cmp(sortVal(plain(a.cells[c])), sortVal(plain(b.cells[c])));
        });
      }
      ths.forEach(function (th, i) {
        th.classList.toggle('srt-a', !!state.sort && state.sort.col === i && state.sort.dir === 'asc');
        th.classList.toggle('srt-d', !!state.sort && state.sort.col === i && state.sort.dir === 'desc');
      });

      /* skryté stĺpce */
      ths.forEach(function (th, i) {
        var hide = state.hidden.indexOf(i) !== -1;
        th.style.display = hide ? 'none' : '';
        oRow.cells[i].style.display = hide ? 'none' : '';
        fRow.cells[i].style.display = hide ? 'none' : '';
        rows.forEach(function (r) { r.cells[i].style.display = hide ? 'none' : ''; });
      });

      /* zoskupenie */
      Array.prototype.slice.call(tbody.querySelectorAll('tr.hx-gx-grp')).forEach(function (g) {
        g.parentNode.removeChild(g);
      });
      rows.forEach(function (r) { r.style.display = 'none'; });

      var visible = ths.length - state.hidden.length;
      if (state.group !== null && shown.length) {
        var gi = state.group;
        var order = [];
        var buckets = {};
        shown.forEach(function (r) {
          var k = plain(r.cells[gi]) || '(prázdne)';
          if (!buckets[k]) { buckets[k] = []; order.push(k); }
          buckets[k].push(r);
        });
        order.sort(function (a, b) { return cmp(sortVal(a), sortVal(b)); });
        order.forEach(function (k) {
          var gr = document.createElement('tr');
          gr.className = 'hx-gx-grp';
          var td = document.createElement('td');
          td.colSpan = visible;
          /* hodnota skupiny je text z bunky (zadal ho používateľ) – vždy escapovať */
          td.innerHTML = '<i class="fa-solid fa-caret-down"></i> ' + esc(k)
            + ' <span>(' + buckets[k].length + ')</span>';
          gr.appendChild(td);
          gr.addEventListener('click', function () {
            var open = !gr.classList.toggle('closed');
            buckets[k].forEach(function (r) { r.style.display = open ? '' : 'none'; });
            td.querySelector('i').className = open
              ? 'fa-solid fa-caret-down' : 'fa-solid fa-caret-right';
          });
          tbody.appendChild(gr);
          buckets[k].forEach(function (r) { r.style.display = ''; tbody.appendChild(r); });
        });
      } else {
        shown.forEach(function (r) { r.style.display = ''; tbody.appendChild(r); });
      }

      drawBar();
      var total = rows.length;
      var txt = shown.length === total
        ? 'Spolu ' + total + ' ' + sklon(total)
        : 'Zobrazených ' + shown.length + ' z ' + total + ' ' + sklon(total);
      if (count) {
        count.textContent = txt;
      } else if (shown.length !== total) {
        if (!pager.hasAttribute('data-orig')) {
          pager.setAttribute('data-orig', pager.textContent);
        }
        pager.textContent = txt;
      } else if (pager.hasAttribute('data-orig')) {
        pager.textContent = pager.getAttribute('data-orig');
      }
    }

    function sklon(n) {
      if (n === 1) { return 'záznam'; }
      if (n >= 2 && n <= 4) { return 'záznamy'; }
      return 'záznamov';
    }

    /* ---------- uložené zostavy ----------
       Používateľ si vie pomenovať nastavenie stĺpcov, triedenia a
       zoskupenia a kedykoľvek sa k nemu vrátiť. Drží sa v prehliadači,
       takže na serveri netreba nič. */
    /* Zostavy sú na serveri, takže ich používateľ nájde aj na inom
       počítači a môže ich dať kolegom. Keď server nie je po ruke
       (výpadok, starší inštalát), padne sa späť na pamäť prehliadača,
       aby sa o nastavenie neprišlo. */
    /* Dotaz v adrese bez `p` – to je obrazovka, tá sa nemení. Pri
       serverovej mriežke sú filtre práve tam, nie v stránke. */
    function qsNow() {
      var u = new URLSearchParams(location.search);
      u.delete('p');
      return u.toString();
    }

    /**
     * Čo si zostava pamätá.
     *
     * Okrem triedenia a skrytých stĺpcov aj samotné filtre – bez nich
     * uložená zostava ukázala prázdnu tabuľku s pekne zoradenými stĺpcami
     * a používateľ si filtre musel vypísať znovu.
     */
    function viewCfg() {
      var cfg = {
        sort: state.sort,
        hidden: state.hidden,
        group: state.group,
        ops: state.ops,
        filters: state.filters
      };
      if (serverSide) { cfg.qs = qsNow(); }
      return cfg;
    }

    function viewApply(v) {
      state.sort    = v.sort || null;
      state.hidden  = v.hidden || [];
      state.group   = (v.group === undefined ? null : v.group);
      state.ops     = v.ops || {};
      state.filters = v.filters || {};
      store(key + ':sort', state.sort);
      store(key + ':hidden', state.hidden);
      store(key + ':group', state.group);
      store(key + ':ops', state.ops);
      /* Preskočené stĺpce (bez filtra) nemajú ani políčko, ani prepínač
         operácie – preto sa ide po bunkách riadka, nie po poradí prvkov.
         Inak by sa od prvého preskočeného stĺpca všetko posunulo. */
      Array.prototype.forEach.call(oRow.cells, function (td, i) {
        var sl = td.querySelector('select');
        if (!sl) { return; }
        sl.value = state.ops[i] || 'contains';
        sl.dispatchEvent(new Event('change', { bubbles: false }));
      });
      Array.prototype.forEach.call(fRow.cells, function (td, i) {
        var inp = td.querySelector('input.hx-gx-f');
        if (inp) { inp.value = state.filters[i] || ''; }
      });
      apply();

      /* Serverová mriežka si riadky vypýta nanovo – filtre sú v adrese. */
      if (serverSide && typeof v.qs === 'string' && v.qs !== qsNow()) {
        var u = new URLSearchParams(v.qs);
        u.set('p', pageName());
        location.search = '?' + u.toString();
      }
    }

    var API = 'index.php?p=api&act=views';
    function tok() {
      var m = document.querySelector('meta[name="csrf"]');
      return m ? m.getAttribute('content') : '';
    }
    function pageName() {
      var m = document.querySelector('meta[name="page"]');
      return m ? m.getAttribute('content') : (document.body.getAttribute('data-page') || '');
    }

    var viewPeople = [];   // kolegovia, ktorým sa dá zostava sprístupniť

    function viewsLoad(done) {
      fetch(API + '&page=' + encodeURIComponent(pageName()) + '&grid=' + idx, {
        headers: { 'X-Requested-With': 'fetch' }
      })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
        .then(function (d) {
          viewPeople = d.people || [];
          done(d.views || [], true);
        })
        .catch(function () {
          /* server nedostupný – použijeme to, čo je v prehliadači */
          var local = load(key + ':views', {});
          done(Object.keys(local).sort().map(function (n) {
            return { id: 0, name: n, config: local[n], mine: true, shared: 0, local: true };
          }), false);
        });
    }

    function viewsPost(data, done) {
      var body = new URLSearchParams(data);
      body.set('csrf', tok());
      body.set('page', pageName());
      body.set('grid', String(idx));
      fetch(API, { method: 'POST', body: body })
        .then(function (r) { return r.json(); })
        .then(function (d) { done(!d.error, d.error || ''); })
        .catch(function () { done(false, 'Server neodpovedal.'); });
    }

    /* ---------------------------------------------------------------
     * Okno zostavy: názov a komu je prístupná.
     *
     * Nahrádza prompt() a confirm(). Tie vedeli len „áno/nie" a prístup
     * konkrétnym ľuďom sa cez ne zadať nedal.
     * --------------------------------------------------------------- */
    function viewDialog(opts) {
      closeMenu();
      var back = document.createElement('div');
      back.className = 'hx-gx-dlg-back';
      var dlg = document.createElement('div');
      dlg.className = 'hx-gx-dlg';

      var sh = opts.shared || 0;
      var chosen = (opts.users || []).slice();

      var people = viewPeople.map(function (p) {
        return '<label><input type="checkbox" value="' + p.id + '"'
             + (chosen.indexOf(p.id) !== -1 ? ' checked' : '') + '> '
             + esc(p.name) + '</label>';
      }).join('');

      dlg.innerHTML =
          '<div class="hd">' + esc(opts.title) + '</div>'
        + '<div class="bd">'
        + (opts.askName
            ? '<label class="fl">Názov zostavy'
              + '<input type="text" class="nm" maxlength="80" value="'
              + esc(opts.name || '') + '"></label>'
            : '<div class="fl nmfix">' + esc(opts.name || '') + '</div>')
        + '<div class="cap">Kto zostavu uvidí</div>'
        + '<label><input type="radio" name="sv-acc" value="0"'
            + (sh === 0 ? ' checked' : '') + '> Len ja</label>'
        + '<label><input type="radio" name="sv-acc" value="1"'
            + (sh === 1 ? ' checked' : '') + '> Všetci v spoločnosti</label>'
        + '<label><input type="radio" name="sv-acc" value="2"'
            + (sh === 2 ? ' checked' : '') + '> Vybraní ľudia</label>'
        + '<div class="who">'
        + (people || '<i class="none">V spoločnosti nie je nikto ďalší.</i>')
        + '</div>'
        + '</div>'
        + '<div class="ft">'
        + '<button type="button" class="ok">Uložiť</button>'
        + '<button type="button" class="no">Zrušiť</button>'
        + '</div>';

      back.appendChild(dlg);
      document.body.appendChild(back);

      var nm  = dlg.querySelector('.nm');
      var who = dlg.querySelector('.who');

      /* Zoznam ľudí má zmysel len pri voľbe „vybraní" – inak mätie. */
      function sync() {
        var r = dlg.querySelector('input[name="sv-acc"]:checked');
        who.classList.toggle('on', r && r.value === '2');
      }
      dlg.querySelectorAll('input[name="sv-acc"]').forEach(function (r) {
        r.addEventListener('change', sync);
      });
      sync();

      function close() { back.remove(); }
      back.addEventListener('mousedown', function (e) { if (e.target === back) { close(); } });
      dlg.querySelector('.no').addEventListener('click', close);
      document.addEventListener('keydown', function esckey(e) {
        if (e.key === 'Escape') { close(); document.removeEventListener('keydown', esckey); }
      });

      dlg.querySelector('.ok').addEventListener('click', function () {
        var name = nm ? nm.value.trim() : (opts.name || '');
        if (opts.askName && !name) {
          nm.focus();
          return;
        }
        var r = dlg.querySelector('input[name="sv-acc"]:checked');
        var ids = [];
        who.querySelectorAll('input:checked').forEach(function (c) { ids.push(c.value); });
        close();
        opts.done(name, r ? parseInt(r.value, 10) : 0, ids.join(','));
      });

      if (nm) { nm.focus(); nm.select(); }
    }

    function viewMenu(x, y) {
      closeMenu();
      menu = document.createElement('div');
      menu.className = 'hx-gx-menu actions views';
      menu.innerHTML = '<div class="hd">Uložené zostavy</div>'
        + '<div class="none">Načítavam…</div>';
      document.body.appendChild(menu);
      place(menu, x, y);

      viewsLoad(function (list, online) {
        if (!menu) { return; }
        menu.innerHTML = '<div class="hd">Uložené zostavy</div>';
        if (!list.length) {
          var e0 = document.createElement('div');
          e0.className = 'none';
          e0.textContent = online ? 'Zatiaľ žiadna' : 'Zatiaľ žiadna (server nedostupný)';
          menu.appendChild(e0);
        }

        /* Po každej zmene sa ponuka načíta znovu – zoznam tak vždy
           zodpovedá tomu, čo je na serveri, nie tomu, čo si pamätáme. */
        function again() { viewMenu(x, y); }

        list.forEach(function (v) {
          var it = document.createElement('button');
          it.type = 'button';
          var who = v.shared === 1 ? 'users'
                  : (v.shared === 2 ? 'user-group' : 'lock');
          it.innerHTML =
              '<i class="fa-solid fa-' + (v.default ? 'star' : 'table-list') + '"></i> '
            + '<span class="nm">' + esc(v.name) + '</span>'
            + (v.mine
                ? ' <i class="fa-solid fa-' + who + ' sh" title="Kto ju vidí"></i>'
                : ' <small>(' + esc(v.owner || 'kolega') + ')</small>')
            + (v.mine && !v.local
                ? ' <b class="df" title="Použiť po otvorení obrazovky">&#9733;</b>'
                  + ' <b class="ac" title="Komu sprístupniť">&#9881;</b>'
                : '')
            + (v.mine ? ' <b class="rm" title="Zmazať zostavu">&times;</b>' : '');

          it.addEventListener('click', function (ev) {
            var t = ev.target;

            if (t.classList && t.classList.contains('rm')) {
              if (v.local) {
                var lo = load(key + ':views', {});
                delete lo[v.name];
                store(key + ':views', lo);
                again();
                return;
              }
              viewsPost({ op: 'delete', id: v.id }, function (ok, err) {
                if (!ok) { hint(err); }
                again();
              });
              return;
            }

            if (t.classList && t.classList.contains('df')) {
              viewsPost({ op: 'default', id: v.id }, function (ok, err) {
                hint(ok ? 'Zostava „' + v.name + '" sa použije po otvorení obrazovky.' : err);
                again();
              });
              return;
            }

            if (t.classList && t.classList.contains('ac')) {
              viewDialog({
                title: 'Komu sprístupniť zostavu',
                name: v.name,
                askName: false,
                shared: v.shared,
                users: v.users || [],
                done: function (n, shared, users) {
                  viewsPost({ op: 'access', id: v.id, shared: shared, users: users },
                    function (ok, err) {
                      hint(ok ? 'Prístup k zostave „' + v.name + '" je zmenený.' : err);
                      again();
                    });
                }
              });
              return;
            }

            viewApply(v.config || {});
            closeMenu();
          });
          menu.appendChild(it);
        });

        var add = document.createElement('button');
        add.type = 'button';
        add.className = 'all';
        add.textContent = 'Uložiť túto zostavu…';
        add.addEventListener('click', function () {
          if (!online) {
            var n = prompt('Názov zostavy:', 'Moja zostava');
            if (!n || !n.trim()) { return; }
            var lo = load(key + ':views', {});
            lo[n.trim()] = viewCfg();
            store(key + ':views', lo);
            hint('Server nie je dostupný – zostava je uložená len v tomto prehliadači.');
            closeMenu();
            return;
          }
          viewDialog({
            title: 'Uložiť zostavu',
            name: 'Moja zostava',
            askName: true,
            shared: 0,
            users: [],
            done: function (name, shared, users) {
              viewsPost({
                op: 'save', name: name, config: JSON.stringify(viewCfg()),
                shared: shared, users: users
              }, function (ok, err) {
                hint(ok ? 'Zostava „' + name + '" je uložená.' : err);
              });
            }
          });
        });
        menu.appendChild(add);
        place(menu, x, y);
      });
    }

    /* Zostava označená hviezdičkou sa použije hneď po otvorení obrazovky,
       ale len keď si používateľ na tejto mriežke ešte nič nenastavil. */
    if (!load(key + ':touched', false)) {
      viewsLoad(function (list) {
        var d = list.filter(function (v) { return v.default; })[0];
        if (d) { viewApply(d.config || {}); }
      });
    }

    /* zoskupenie: ponuka stĺpcov */
    function groupMenu(x, y) {
      closeMenu();
      menu = document.createElement('div');
      menu.className = 'hx-gx-menu actions';
      menu.innerHTML = '<div class="hd">Zoskupiť podľa stĺpca</div>';
      ths.forEach(function (th, i) {
        if (state.hidden.indexOf(i) !== -1) { return; }
        if (th.classList.contains('hx-gx-noflt')) { return; }
        var it = document.createElement('button');
        it.type = 'button';
        it.innerHTML = '<i class="fa-solid fa-layer-group"></i> '
          + esc(plain(th) || 'stĺpec ' + (i + 1));
        it.addEventListener('click', function () {
          state.group = i;
          store(key + ':group', i);
          store(key + ':touched', true);
          closeMenu();
          apply();
        });
        menu.appendChild(it);
      });
      var off = document.createElement('button');
      off.type = 'button';
      off.className = 'all';
      off.textContent = 'Zrušiť zoskupenie';
      off.addEventListener('click', function () {
        state.group = null;
        store(key + ':group', null);
        closeMenu();
        apply();
      });
      menu.appendChild(off);
      document.body.appendChild(menu);
      place(menu, x, y);
    }

    /* ---------- graf z mriežky ----------
       Z prehľadu sa dá spraviť graf – bez knižnice:
       stĺpce sa kreslia priamo do SVG. Berie sa prvý textový stĺpec ako
       popis a vybraný číselný stĺpec ako hodnota; keď je riadkov veľa,
       zobrazí sa prvých dvadsať podľa veľkosti, zvyšok ako „ostatné". */
    function numericCols() {
      var out = [];
      ths.forEach(function (th, i) {
        if (state.hidden.indexOf(i) !== -1) { return; }
        if (th.classList.contains('hx-gx-noflt')) { return; }
        var n = 0, seen = 0;
        rows.forEach(function (r) {
          if (r.style.display === 'none') { return; }
          var v = plain(r.cells[i]);
          if (v === '') { return; }
          seen++;
          if (sortVal(v).n !== null) { n++; }
        });
        if (seen > 0 && n / seen > 0.8) { out.push(i); }
      });
      return out;
    }

    function labelCol() {
      for (var i = 0; i < ths.length; i++) {
        if (state.hidden.indexOf(i) !== -1) { continue; }
        if (ths[i].classList.contains('hx-gx-noflt')) { continue; }
        var num = 0, seen = 0;
        rows.forEach(function (r) {
          if (r.style.display === 'none') { return; }
          var v = plain(r.cells[i]);
          if (v === '') { return; }
          seen++;
          if (sortVal(v).n !== null) { num++; }
        });
        if (seen > 0 && num / seen <= 0.8) { return i; }
      }
      return 0;
    }

    function chartMenu(x, y) {
      closeMenu();
      var cols = numericCols();
      menu = document.createElement('div');
      menu.className = 'hx-gx-menu actions';
      menu.innerHTML = '<div class="hd">Graf podľa stĺpca</div>';
      if (!cols.length) {
        var e0 = document.createElement('div');
        e0.className = 'none';
        e0.textContent = 'V mriežke nie je číselný stĺpec';
        menu.appendChild(e0);
      }
      cols.forEach(function (i) {
        var it = document.createElement('button');
        it.type = 'button';
        it.innerHTML = '<i class="fa-solid fa-chart-column"></i> ' + esc(plain(ths[i]));
        it.addEventListener('click', function () {
          closeMenu();
          drawChart(labelCol(), i);
        });
        menu.appendChild(it);
      });
      document.body.appendChild(menu);
      place(menu, x, y);
    }

    function drawChart(li, vi) {
      var data = [];
      rows.forEach(function (r) {
        if (r.style.display === 'none' || r.classList.contains('hx-gx-grp')) { return; }
        var v = sortVal(plain(r.cells[vi])).n;
        if (v === null) { return; }
        data.push({ label: plain(r.cells[li]) || '—', value: v });
      });
      if (!data.length) { hint('Z tejto mriežky sa graf nedá nakresliť.'); return; }

      data.sort(function (a, b) { return Math.abs(b.value) - Math.abs(a.value); });
      if (data.length > 20) {
        var rest = data.slice(20).reduce(function (s, d) { return s + d.value; }, 0);
        data = data.slice(0, 20);
        data.push({ label: 'ostatné (' + (rows.length - 20) + ')', value: rest });
      }

      var max = Math.max.apply(null, data.map(function (d) { return Math.abs(d.value); })) || 1;
      var bh = 22, gap = 4, left = 190, right = 90, top = 34;
      var h = top + data.length * (bh + gap) + 14;
      var w = 860;
      var bw = w - left - right;

      var svg = '<svg viewBox="0 0 ' + w + ' ' + h + '" width="100%" height="' + h + '" '
              + 'xmlns="http://www.w3.org/2000/svg" font-family="inherit">';
      svg += '<text x="8" y="20" font-size="13" font-weight="600" fill="#1d3a52">'
           + esc(plain(ths[vi])) + ' podľa ' + esc(plain(ths[li])) + '</text>';
      data.forEach(function (d, k) {
        var y = top + k * (bh + gap);
        var len = Math.max(1, Math.abs(d.value) / max * bw);
        var col = d.value < 0 ? '#c0392b' : '#0097dc';
        svg += '<text x="' + (left - 6) + '" y="' + (y + 15) + '" font-size="11" '
             + 'text-anchor="end" fill="#2a2d2a">'
             + esc(d.label.length > 30 ? d.label.slice(0, 29) + '…' : d.label) + '</text>';
        svg += '<rect x="' + left + '" y="' + y + '" width="' + len + '" height="' + bh
             + '" fill="' + col + '" rx="1"/>';
        svg += '<text x="' + (left + len + 6) + '" y="' + (y + 15) + '" font-size="11" '
             + 'fill="#4a4d49">'
             + d.value.toLocaleString('sk-SK', { maximumFractionDigits: 2 }) + '</text>';
      });
      svg += '</svg>';

      showPanel('Graf', svg);
    }

    /* ---------- Master x Detail ----------
       Spodná časť obrazovky ukáže podrobnosti označeného riadku: všetky
       jeho stĺpce pod sebou vrátane skrytých. Pri širokej mriežke je to
       rýchlejšie než vodorovné posúvanie. */
    var detailBox = null;
    function detailToggle(btn) {
      if (detailBox) {
        detailBox.remove();
        detailBox = null;
        btn.classList.remove('on');
        return;
      }
      detailBox = document.createElement('div');
      detailBox.className = 'hx-gx-detail';
      table.closest('.hx-grid-wrap, .hx-panel, body').appendChild(detailBox);
      btn.classList.add('on');
      renderDetail();
    }

    function renderDetail() {
      if (!detailBox) { return; }
      var r = selRow();
      if (!r) {
        detailBox.innerHTML = '<div class="hd">Podrobnosti</div>'
          + '<div class="none">Označte riadok kliknutím.</div>';
        return;
      }
      var html = '<div class="hd">Podrobnosti označeného riadku</div><dl>';
      ths.forEach(function (th, i) {
        if (th.classList.contains('hx-gx-noflt')) { return; }
        var v = plain(r.cells[i]);
        html += '<dt>' + esc(plain(th)) + '</dt><dd>' + esc(v || '—') + '</dd>';
      });
      html += '</dl>';
      detailBox.innerHTML = html;
    }

    /* ---------- vyskakovací panel na graf ---------- */
    function showPanel(title, inner) {
      var old = document.getElementById('hxGxPanel');
      if (old) { old.remove(); }
      var p = document.createElement('div');
      p.id = 'hxGxPanel';
      p.className = 'hx-gx-panel';
      p.innerHTML = '<div class="hd">' + esc(title)
        + '<button type="button" title="Zavrieť">&times;</button></div>'
        + '<div class="bd">' + inner + '</div>';
      document.body.appendChild(p);
      p.querySelector('button').addEventListener('click', function () { p.remove(); });
      p.addEventListener('click', function (e) { e.stopPropagation(); });
    }

    /* Ovládanie z pásu kariet. Platí na prvú mriežku na obrazovke –
       tá je tá hlavná, pod ňou bývajú už len súhrny a prílohy. */
    if (idx === 0) {
      document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-grid-act],[data-grid-cols],[data-grid-filters],[data-grid-ungroup]');
        if (!b) { return; }
        e.preventDefault();
        var act = b.getAttribute('data-grid-act')
          || (b.hasAttribute('data-grid-cols') ? 'cols'
             : b.hasAttribute('data-grid-filters') ? 'filters' : 'ungroup');
        var box = b.getBoundingClientRect();
        var r;

        switch (act) {
          case 'cols':
            columnMenu(box.left, box.bottom + 2);
            break;

          case 'views':
            viewMenu(box.left, box.bottom + 2);
            break;

          case 'group':
            groupMenu(box.left, box.bottom + 2);
            break;

          case 'ungroup':
            state.group = null;
            store(key + ':group', null);
            apply();
            break;

          case 'filters':
            if (oRow.classList.toggle('hidden')) {
              fRow.classList.add('hidden');
              state.filters = {};
              state.ops = {};
              store(key + ':ops', {});
              Array.prototype.forEach.call(fRow.querySelectorAll('input'), function (i) {
                i.value = ''; i.disabled = false;
              });
              Array.prototype.forEach.call(oRow.querySelectorAll('select'), function (s) {
                s.value = 'contains';
              });
              apply();
            } else {
              fRow.classList.remove('hidden');
            }
            b.classList.toggle('on', !oRow.classList.contains('hidden'));
            try { localStorage.setItem('hxFiltersOn', oRow.classList.contains('hidden') ? '0' : '1'); } catch (e) { /* nevadí */ }
            break;

          case 'find':
            oRow.classList.remove('hidden');
            fRow.classList.remove('hidden');
            var f = fRow.querySelector('input:not([disabled])');
            if (f) { f.focus(); f.select(); }
            break;

          case 'edit':
          case 'delete':
            r = selRow();
            if (!r) { hint('Najprv kliknutím označte riadok.'); break; }
            var a = rowLink(r, act);
            if (!a) {
              hint(act === 'delete'
                ? 'Tento záznam sa odtiaľto zrušiť nedá.'
                : 'Tento riadok sa nedá otvoriť.');
              break;
            }
            a.click();
            break;

          case 'chart':
            chartMenu(box.left, box.bottom + 2);
            break;

          case 'detail':
            detailToggle(b);
            break;

          /* Tlač a strom tu nie sú naschvál: s mriežkou nesúvisia a
             obsluhuje ich app.js, aby fungovali aj na obrazovkách, kde
             žiadna mriežka nie je (formulár, príručka, nastavenia). */
        }
      });
    }

    apply();
    table.classList.add('hx-gx-on');
  }

  function sklonInit() {
    var tables = document.querySelectorAll('table.hx-grid');
    Array.prototype.forEach.call(tables, function (t, i) {
      try { enhance(t, i); } catch (e) { /* mriežka funguje aj bez rozšírenia */ }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', sklonInit);
  } else {
    sklonInit();
  }
}());
