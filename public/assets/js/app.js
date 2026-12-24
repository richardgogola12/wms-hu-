/* ============================ RGA WMS – JS ============================ */
(function () {
  'use strict';

  /**
   * Text do HTML.
   *
   * Názvy tovaru a kódy idú do stránky cez innerHTML, takže znak `<`
   * v názve by sa inak vykreslil ako značka – a keby ho tam niekto
   * dal naschvál, spustil by vlastný skript. Preto cez textContent,
   * ktorý to spraví za nás.
   */
  function escHtml(v) {
    const d = document.createElement('div');
    d.textContent = (v === null || v === undefined) ? '' : String(v);
    return d.innerHTML;
  }
  window.hxEscHtml = escHtml;

  /**
   * Plávajúci zoznam (našepkávač, výber, ponuka filtra).
   *
   * Zoznam sa presunie priamo pod <body> a pripne k oknu pod svoje pole.
   * Panel, tabuľka ani okno s vlastným posúvaním ho tak nikdy neorežú
   * (predtým sa zoznam tovaru v paneli „Pridanie položky" zmestil len
   * na jeden riadok) a je vždy nad ostatným obsahom – vrstvy:
   *   lišty 20–40 · plávajúce zoznamy 1500 · hľadanie Ctrl+K 1900 · cookies 2000
   * Pri posune alebo zmene okna sa zoznam posunie s poľom; keď pole
   * odíde z obrazovky, zoznam sa zavrie.
   */
  /* Ponuky Bootstrapu (Prejsť na, Ďalšie, Tlač, ponuky v riadkoch) sa tiež
     pripnú k oknu, aby ich neorezal panel ani tabuľka s posúvaním. */
  try {
    if (window.bootstrap && bootstrap.Dropdown && bootstrap.Dropdown.Default) {
      bootstrap.Dropdown.Default.popperConfig = function (cfg) {
        cfg.strategy = 'fixed';
        return cfg;
      };
    }
  } catch (e) { /* ponuky fungujú aj bez toho */ }

  window.hxFloat = function (pop, anchor, o) {
    o = o || {};
    pop.classList.add('hx-float');
    document.body.appendChild(pop);
    function shown() { return !pop.hidden && pop.style.display !== 'none'; }
    function place() {
      if (!shown()) { return; }
      var r = anchor.getBoundingClientRect();
      var vh = window.innerHeight, vw = document.documentElement.clientWidth;
      if (r.bottom < 0 || r.top > vh || (r.width === 0 && r.height === 0)) {
        if (o.onAway) { o.onAway(); } else { pop.hidden = true; }
        return;
      }
      var gap = o.gap || 3;
      var below = vh - r.bottom - gap - 8;
      var above = r.top - gap - 8;
      var up = below < (o.minBelow || 200) && above > below;
      pop.classList.toggle('up', up);
      if (o.matchWidth !== false) { pop.style.minWidth = r.width + 'px'; }
      var room = Math.max(120, up ? above : below);
      var sc = o.scrollEl || pop;
      sc.style.maxHeight = Math.min(o.maxHeight || 380, room - (o.chrome || 0)) + 'px';
      if (up) { pop.style.top = 'auto'; pop.style.bottom = (vh - r.top + gap) + 'px'; }
      else { pop.style.bottom = 'auto'; pop.style.top = (r.bottom + gap) + 'px'; }
      var w = pop.offsetWidth;
      var left = Math.max(4, Math.min(r.left, vw - w - 4));
      pop.style.left = left + 'px';
      pop.style.right = 'auto';
    }
    window.addEventListener('scroll', function (e) {
      if (shown() && !pop.contains(e.target)) { place(); }
    }, true);
    window.addEventListener('resize', place);
    return { place: place };
  };

  /* ---------- hodiny v hornom paneli ---------- */
  const clock = document.getElementById('hxClock');
  if (clock) {
    const tick = () => {
      const d = new Date();
      clock.textContent = d.toLocaleDateString('sk-SK') + ' ' +
        d.toLocaleTimeString('sk-SK', { hour: '2-digit', minute: '2-digit' });
    };
    tick(); setInterval(tick, 20000);
  }

  /* ---------- rozbaľovanie skupín v strome ---------- */
  document.querySelectorAll('[data-toggle-group]').forEach(function (el) {
    const id = el.getAttribute('data-toggle-group');
    const box = document.getElementById(id);
    if (localStorage.getItem('hx_grp_' + id) === '0') {
      el.classList.add('collapsed'); box && box.classList.add('hidden');
    }
    el.addEventListener('click', function () {
      el.classList.toggle('collapsed');
      if (box) box.classList.toggle('hidden');
      localStorage.setItem('hx_grp_' + id, box && box.classList.contains('hidden') ? '0' : '1');
    });
  });

  /* ---------- hľadanie v strome ----------
     Strom je zámerne zbalený, takže hľadanie je rýchlejšie než klikanie.
     Pri písaní sa vetvy s nájdenými položkami samy otvoria; po zmazaní
     textu sa strom vráti do pôvodného stavu. */
  const find = document.getElementById('hxTreeFind');
  if (find) {
    const nodes = Array.prototype.slice.call(
      document.querySelectorAll('.hx-tree .hx-group .hx-node'));
    const groups = Array.prototype.slice.call(
      document.querySelectorAll('.hx-tree .hx-group'));
    const fold = (s) => s.toLowerCase()
      .normalize('NFD').replace(/[̀-ͯ]/g, '');
    const was = groups.map((g) => ({
      t: g.querySelector('.hx-group-title').classList.contains('collapsed'),
      i: g.querySelector('.hx-group-items').classList.contains('hidden')
    }));

    find.addEventListener('input', function () {
      const q = fold(find.value.trim());
      if (q === '') {
        nodes.forEach((n) => { n.style.display = ''; });
        groups.forEach((g, i) => {
          g.style.display = '';
          g.querySelector('.hx-group-title').classList.toggle('collapsed', was[i].t);
          g.querySelector('.hx-group-items').classList.toggle('hidden', was[i].i);
        });
        return;
      }
      groups.forEach(function (g) {
        let hit = 0;
        g.querySelectorAll('.hx-node').forEach(function (n) {
          const ok = fold(n.textContent).indexOf(q) !== -1;
          n.style.display = ok ? '' : 'none';
          if (ok) { hit++; }
        });
        g.style.display = hit ? '' : 'none';
        g.querySelector('.hx-group-title').classList.remove('collapsed');
        g.querySelector('.hx-group-items').classList.remove('hidden');
      });
    });
    find.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { find.value = ''; find.dispatchEvent(new Event('input')); }
      if (e.key === 'Enter') {
        const first = nodes.find((n) => n.style.display !== 'none'
          && n.closest('.hx-group').style.display !== 'none');
        if (first) { first.click(); }
      }
    });
  }

  /* ---------- vygenerovanie vlastného EAN-13 ----------
     Tovar bez kódu od výrobcu potrebuje vlastný. Kód prideľuje server
     z firemného prefixu, aby dvaja ľudia naraz nedostali ten istý. */
  const genEan = document.getElementById('genEan');
  if (genEan) {
    genEan.addEventListener('click', function () {
      const box = document.getElementById('eanBox');
      if (box && box.value.trim() !== '' &&
          !confirm('Políčko už kód obsahuje. Prepísať ho novým?')) { return; }
      const tok = document.querySelector('input[name="csrf"]');
      genEan.disabled = true;
      fetch('index.php?p=api&act=ean', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: "csrf=" + encodeURIComponent(tok ? tok.value : '')
      })
        .then((r) => r.json())
        .then((d) => {
          if (d.ean) { box.value = d.ean; box.focus(); }
          else { alert(d.error || 'Kód sa nepodarilo vygenerovať.'); }
        })
        .catch(() => alert('Server neodpovedal.'))
        .finally(() => { genEan.disabled = false; });
    });
  }

  /* ---------- potvrdenie akcií ---------- */
  document.addEventListener('click', function (e) {
    const el = e.target.closest('[data-confirm]');
    if (el && !confirm(el.getAttribute('data-confirm'))) {
      e.preventDefault(); e.stopPropagation();
    }
  });

  /* ---------- označenie riadku mriežky ---------- */
  document.querySelectorAll('table.hx-grid tbody tr').forEach(function (tr) {
    tr.addEventListener('click', function () {
      const t = tr.closest('table');
      t.querySelectorAll('tr.hx-row-sel').forEach(x => x.classList.remove('hx-row-sel'));
      tr.classList.add('hx-row-sel');
    });
  });

  /* ---------- automatické odoslanie filtra ---------- */
  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form && el.form.submit(); });
  });

  /* ---------- vyhľadávanie tovaru (autocomplete) ---------- */
  document.querySelectorAll('[data-product-search]').forEach(function (input) {
    const targetId = input.getAttribute('data-target-id');
    const wh = input.getAttribute('data-warehouse') || '0';
    const box = document.createElement('div');
    box.className = 'hx-ac-list';
    input.parentNode.classList.add('hx-ac');
    const fl = window.hxFloat(box, input, { maxHeight: 340,
      onAway: function () { box.style.display = 'none'; } });
    let timer = null, idx = -1, rows = [];

    const render = function () {
      if (!rows.length) { box.style.display = 'none'; return; }
      box.innerHTML = rows.map((r, i) =>
        '<div data-i="' + i + '" class="' + (i === idx ? 'sel' : '') + '">' +
        '<span class="ac-code">' + escHtml(r.code) + '</span> ' + escHtml(r.name) +
        '<span class="ac-stock">sklad: ' + escHtml(r.stock) + ' '
        + escHtml(r.unit) + '</span></div>').join('');
      box.style.display = 'block';
      fl.place();
      const at = box.querySelector('.sel');
      if (at) { at.scrollIntoView({ block: 'nearest' }); }
    };

    const pick = function (r) {
      input.value = r.code + ' – ' + r.name;
      const hid = document.getElementById(targetId);
      if (hid) hid.value = r.id;
      const pr = document.getElementById(targetId + '_price');
      if (pr && !parseFloat(pr.value)) pr.value = r.price;
      box.style.display = 'none';
      const qty = document.getElementById(targetId + '_qty');
      if (qty) { qty.focus(); qty.select(); }
    };

    input.addEventListener('input', function () {
      const hid = document.getElementById(targetId);
      if (hid) hid.value = '';
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { box.style.display = 'none'; return; }
      timer = setTimeout(function () {
        fetch('api/product_search.php?q=' + encodeURIComponent(q) + '&wh=' + wh)
          .then(r => r.json())
          .then(d => { rows = d.items || []; idx = rows.length ? 0 : -1; render(); })
          .catch(() => { box.style.display = 'none'; });
      }, 220);
    });

    input.addEventListener('keydown', function (e) {
      if (box.style.display !== 'block') return;
      if (e.key === 'ArrowDown') { idx = Math.min(idx + 1, rows.length - 1); render(); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { idx = Math.max(idx - 1, 0); render(); e.preventDefault(); }
      else if (e.key === 'Enter') { if (rows[idx]) { pick(rows[idx]); e.preventDefault(); } }
      else if (e.key === 'Escape') { box.style.display = 'none'; }
    });

    box.addEventListener('mousedown', function (e) {
      const d = e.target.closest('[data-i]');
      if (d) pick(rows[parseInt(d.getAttribute('data-i'), 10)]);
    });

    document.addEventListener('click', function (e) {
      if (!input.parentNode.contains(e.target) && !box.contains(e.target)) box.style.display = 'none';
    });
  });

  /* ---------- prepočet riadku (množstvo × cena) ---------- */
  document.addEventListener('input', function (e) {
    if (!e.target.matches('[data-calc-row]')) return;
    const row = e.target.closest('tr');
    if (!row) return;
    const q = parseFloat((row.querySelector('[name^="qty"]') || {}).value || 0) || 0;
    const p = parseFloat((row.querySelector('[name^="price"]') || {}).value || 0) || 0;
    const out = row.querySelector('[data-line-total]');
    if (out) out.textContent = (q * p).toFixed(2).replace('.', ',');
  });

  /* ---------- klávesová skratka F2 = uložiť ---------- */
  document.addEventListener('keydown', function (e) {
    if (e.key === 'F2') {
      /* Tlačidlo Uložiť je v páse kariet – F2 uloží hlavný formulár. */
      const b = document.querySelector('[data-hotkey-save]');
      const f = b ? null : document.querySelector('form[data-main]');
      if (b) { e.preventDefault(); b.click(); }
      else if (f) { e.preventDefault(); if (f.requestSubmit) { f.requestSubmit(); } else { f.submit(); } }
    }
  });
})();

/* =====================================================================
   SKRYTÉ PANELY (data-toggle-box)

   Tlačidlo s `data-toggle-box="id"` otvorí a zavrie panel s tým id –
   balenie zásielky, vybavenie reklamácie, dôvod zrušenia. Panel nezaberá
   miesto, kým ho nikto nepotrebuje.

   Počúva sa na celom dokumente. Kedysi to visel na páse kariet, takže
   tlačidlá v tele stránky (a tie sú všetky) nerobili nič – zásielka sa
   nedala zabaliť, lebo „Zabalené" iba zablikalo.
   ===================================================================== */
(function () {
  document.addEventListener('click', function (e) {
    var box = e.target.closest('[data-toggle-box]');
    if (!box) { return; }
    e.preventDefault();
    var el = document.getElementById(box.getAttribute('data-toggle-box'));
    if (!el) { return; }
    el.hidden = !el.hidden;
    if (!el.hidden) {
      var f = el.querySelector('input:not([type="hidden"]), select, textarea');
      if (f) { f.focus(); }
      el.scrollIntoView({ block: 'nearest' });
    }
  });
}());

/* =====================================================================
   TLAČ A STROM

   Obe fungujú na každej obrazovke, nie iba tam, kde je mriežka. Kedysi
   ich obsluhovala grid.js a na formulári, v príručke či v nastaveniach
   preto nerobili nič – tlačidlo bolo vidieť, ale bolo mŕtve.
   ===================================================================== */
(function () {
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-grid-act="print"],[data-grid-act="tree"]');
    if (!b) { return; }
    e.preventDefault();
    if (b.getAttribute('data-grid-act') === 'print') {
      window.print();
      return;
    }
    document.body.classList.toggle('hx-noside');
    var sb = document.getElementById('hxSidebar');
    if (sb) { sb.classList.toggle('open'); }
  });
}());

/* =====================================================================
   AKCIE STRÁNKY V PÁSE KARIET

   Tlačidlá stránky (Potvrdiť, Uložiť, Zrušiť…) sú v páse, nie v lište
   na stránke. Pás je ale mimo formulárov stránky, preto ich tu treba
   odoslať ručne:

     data-rb-post='{"act":"confirm"}'  pošle POST na aktuálnu adresu
     data-rb-to="…"                     … alebo na inú adresu
     data-rb-confirm="Naozaj?"          najprv sa opýta
     data-rb-submit="1"                 uloží formulár stránky (ako F2)
     data-rb-submit="idFormulára"       … konkrétny formulár
   ===================================================================== */
(function () {
  function csrf() {
    var m = document.querySelector('meta[name="csrf"]');
    return m ? m.getAttribute('content') : '';
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-rb-post],[data-rb-submit]');
    if (!b || b.classList.contains('off')) { return; }
    e.preventDefault();

    var otazka = b.getAttribute('data-rb-confirm');
    if (otazka && !window.confirm(otazka)) { return; }

    /* Uloženie formulára stránky */
    var sub = b.getAttribute('data-rb-submit');
    if (sub !== null) {
      var form = sub !== '1' ? document.getElementById(sub) : null;
      var btn = form ? null : document.querySelector('[data-hotkey-save]');
      if (btn) {
        btn.click();                 /* rovnako ako F2 – prejde aj kontrolou polí */
        return;
      }
      form = form || document.querySelector('form[data-main]')
                  || document.querySelector('.hx-main form[method="post"]');
      if (form) {
        if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
      }
      return;
    }

    /* Akcia odoslaná POST-om */
    var pole;
    try { pole = JSON.parse(b.getAttribute('data-rb-post') || '{}'); } catch (err) { return; }
    var f = document.createElement('form');
    f.method = 'post';
    f.action = b.getAttribute('data-rb-to') || window.location.href;
    f.style.display = 'none';
    var all = Object.assign({ csrf: csrf() }, pole);

    /* Políčka z panelu na stránke (napr. dôvod zrušenia) sa pridajú,
       keď na ne akcia odkazuje cez "_from": "idPanelu". */
    if (all._from) {
      var zdroj = document.getElementById(all._from);
      delete all._from;
      if (zdroj) {
        zdroj.querySelectorAll('input[name],select[name],textarea[name]').forEach(function (x) {
          if ((x.type === 'checkbox' || x.type === 'radio') && !x.checked) { return; }
          all[x.name] = x.value;
        });
      }
    }
    Object.keys(all).forEach(function (k) {
      var i = document.createElement('input');
      i.type = 'hidden';
      i.name = k;
      i.value = all[k];
      f.appendChild(i);
    });
    document.body.appendChild(f);
    f.submit();
  });
}());

/* =====================================================================
   HORNÁ LIŠTA A NÁSTROJE NAD ZOZNAMOM

   Strom vľavo sa dá skryť (tlačidlo v lište, Ctrl+B) a prehliadač si
   to pamätá. Tlač obrazovky funguje aj tam, kde nie je zoznam.
   ===================================================================== */
(function () {
  var KEY = 'hxSideHidden';
  function setSide(hide) {
    document.body.classList.toggle('side-hidden', hide);
    try { localStorage.setItem(KEY, hide ? '1' : '0'); } catch (e) { /* súkromné okno */ }
  }
  try { if (localStorage.getItem(KEY) === '1') { document.body.classList.add('side-hidden'); } } catch (e) { /* nevadí */ }

  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-side-toggle]')) {
      e.preventDefault();
      /* Na úzkej obrazovke je strom vysúvací panel nad obsahom. */
      if (window.matchMedia('(max-width: 900px)').matches) {
        document.body.classList.toggle('side-open');
      } else {
        setSide(!document.body.classList.contains('side-hidden'));
      }
      return;
    }
    if (e.target.closest('[data-print-screen]')) {
      e.preventDefault();
      window.print();
      return;
    }
    /* Klik mimo vysunutého stromu ho na mobile zavrie. */
    if (document.body.classList.contains('side-open') && !e.target.closest('.hx-sidebar')) {
      document.body.classList.remove('side-open');
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey && (e.key === 'b' || e.key === 'B')) {
      e.preventDefault();
      setSide(!document.body.classList.contains('side-hidden'));
    }
  });
}());
