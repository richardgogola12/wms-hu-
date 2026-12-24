/**
 * Výber pracovného skladu.
 *
 * Klik na sklad v hornej lište otvorí okno s tabuľkou skladov. Jeden klik riadok označí,
 * dvojklik ho rovno potvrdí, Enter potvrdí označený, Esc okno zavrie.
 *
 * Zoznam sa ťahá až pri otvorení: stavy zásob po skladoch sú dotaz
 * navyše a nemá zmysel ho robiť na každej stránke pre istotu.
 */
(function () {
  'use strict';

  var status = document.getElementById('hxStatusWarehouse');
  var modal  = document.getElementById('hxWarehouseModal');
  var list   = document.getElementById('hxWhList');
  if (!status || !modal || !list) { return; }

  var loaded = false;
  var sel = -1;
  var rows = [];

  function esc(t) {
    return String(t === null || t === undefined ? '' : t)
      .replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
  }

  function token() {
    var m = document.querySelector('meta[name="csrf"]');
    return m ? m.getAttribute('content') : '';
  }

  function num(v) {
    return Number(v || 0).toLocaleString('sk-SK', { maximumFractionDigits: 3 });
  }

  function open() {
    modal.hidden = false;
    document.body.classList.add('hx-modal-on');
    if (!loaded) { load(); } else { focusList(); }
  }

  function close() {
    modal.hidden = true;
    document.body.classList.remove('hx-modal-on');
  }

  function load() {
    fetch('index.php?p=api&act=warehouses', { headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
      .then(function (d) {
        rows = d.warehouses || [];
        render(d.current || 0);
        loaded = true;
        focusList();
      })
      .catch(function () {
        list.innerHTML = '<div class="hx-modal-err">Zoznam skladov sa nepodarilo načítať. '
          + 'Skúste stránku obnoviť.</div>';
      });
  }

  function render(current) {
    if (!rows.length) {
      list.innerHTML = '<div class="hx-modal-err">Nemáte prístup k žiadnemu skladu. '
        + 'Obráťte sa na správcu.</div>';
      return;
    }
    var h = '<table class="hx-grid hx-wh-pick"><thead><tr>'
          + '<th style="width:90px">Kód</th><th>Názov</th><th style="width:140px">Mesto</th>'
          + '<th style="width:90px" class="hx-num">Lokácií</th>'
          + '<th style="width:120px" class="hx-num">Na sklade</th></tr></thead><tbody>';

    /* „Všetky sklady" je plnohodnotná voľba, nie prázdny stav – vedúci
       potrebuje vidieť naprieč skladmi. */
    h += '<tr data-id="0" class="wh-all' + (current === 0 ? ' sel' : '') + '">'
       + '<td><b>—</b></td><td><i>všetky sklady</i></td><td></td>'
       + '<td class="hx-num"></td><td class="hx-num"></td></tr>';

    rows.forEach(function (w) {
      h += '<tr data-id="' + w.id + '"' + (current === w.id ? ' class="sel"' : '') + '>'
         + '<td><b>' + esc(w.code) + '</b></td>'
         + '<td>' + esc(w.name) + '</td>'
         + '<td>' + esc(w.city) + '</td>'
         + '<td class="hx-num">' + esc(w.loc_count) + '</td>'
         + '<td class="hx-num">' + num(w.qty) + '</td></tr>';
    });
    h += '</tbody></table>';
    h += '<div class="hx-modal-foot">'
       + '<button type="button" class="btn btn-secondary" data-modal-close>Zrušiť</button>'
       + '<button type="button" class="btn btn-success" id="hxWhOk">'
       + '<i class="fa-solid fa-check"></i> Nastaviť sklad</button></div>';
    list.innerHTML = h;

    var trs = list.querySelectorAll('tbody tr');
    sel = 0;
    trs.forEach(function (tr, i) {
      if (tr.classList.contains('sel')) { sel = i; }
      tr.addEventListener('click', function () { mark(i); });
      tr.addEventListener('dblclick', function () { mark(i); apply(); });
    });
    mark(sel);
    document.getElementById('hxWhOk').addEventListener('click', apply);
  }

  function mark(i) {
    var trs = list.querySelectorAll('tbody tr');
    if (!trs.length) { return; }
    sel = Math.max(0, Math.min(i, trs.length - 1));
    trs.forEach(function (tr, k) { tr.classList.toggle('sel', k === sel); });
    trs[sel].scrollIntoView({ block: 'nearest' });
  }

  function focusList() {
    modal.setAttribute('tabindex', '-1');
    modal.focus();
  }

  function apply() {
    var trs = list.querySelectorAll('tbody tr');
    if (!trs.length) { return; }
    var id = trs[sel].getAttribute('data-id');
    var body = new URLSearchParams();
    body.set('csrf', token());
    body.set('warehouse', id);

    fetch('index.php?p=api&act=setwarehouse', { method: 'POST', body: body })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.error) { alert(d.error); return; }
        /* Obrazovka je plná dát z predošlého skladu – jediné poctivé
           riešenie je načítať ju znova. */
        window.location.reload();
      })
      .catch(function () { alert('Sklad sa nepodarilo prepnúť. Skúste to znova.'); });
  }

  /* ---- ovládanie ---- */
  /* Sklad je v hornej lište ako tlačidlo – stačí jeden klik. */
  status.addEventListener('click', function (e) { e.preventDefault(); open(); });

  modal.addEventListener('click', function (e) {
    if (e.target === modal || e.target.closest('[data-modal-close]')) { close(); }
  });

  document.addEventListener('keydown', function (e) {
    if (modal.hidden) {
      /* Ctrl+Shift+S otvorí výber odkiaľkoľvek. */
      if (e.ctrlKey && e.shiftKey && (e.key === 'S' || e.key === 's')) {
        e.preventDefault();
        open();
      }
      return;
    }
    if (e.key === 'Escape') { e.preventDefault(); close(); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); mark(sel + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); mark(sel - 1); }
    else if (e.key === 'Enter') { e.preventDefault(); apply(); }
  });
}());
