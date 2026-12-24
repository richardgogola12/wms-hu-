/**
 * Filter mriežky, ktorý beží na serveri.
 *
 * Políčka v hlavičke patria formuláru `#hxGridFilter`. Tento skript sa
 * stará o to, aby sa formulár odoslal sám – chvíľu po tom, čo človek
 * dopíše, nie po každom písmene. Pol sekundy je dosť na to, aby sa
 * nestihla odoslať každá medziverzia slova, a málo na to, aby to
 * pôsobilo pomaly.
 *
 * Zároveň mení obyčajný `<select>` s operátormi na tlačidlo s ikonou:
 * v stĺpci širokom 60 pixelov sa text „je väčšie alebo rovné" nezmestí,
 * ikona áno.
 */
(function () {
  'use strict';

  /* Formulár je len na obrazovkách, ktoré filtrujú na serveri. Skript
     však beží vždy – tlačidlá operátorov s ikonou potrebuje aj mriežka,
     ktorá si filtruje načítané riadky sama. */
  var form = document.getElementById('hxGridFilter');

  var DELAY = 500;
  var timer = null;

  function submit() {
    if (!form) { return; }
    /* Pri novom filtri sa vraciame na prvú stranu – inak by človek
       skončil na štvrtej strane výsledku, ktorý má dve. */
    var p = form.querySelector('[name="page"]');
    if (p) { p.remove(); }
    form.submit();
  }

  function later() {
    clearTimeout(timer);
    timer = setTimeout(submit, DELAY);
  }

  /* ---- hodnoty ---- */
  if (form) {
  document.querySelectorAll('.hx-gx-filters [form="hxGridFilter"]').forEach(function (el) {
    if (el.tagName === 'SELECT' || el.type === 'date') {
      el.addEventListener('change', submit);
      return;
    }
    el.addEventListener('input', later);
    el.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); clearTimeout(timer); submit(); }
      if (e.key === 'Escape') { el.value = ''; clearTimeout(timer); submit(); }
    });
  });

  }   /* koniec obsluhy hodnôt */

  /* ---- operátory: select → tlačidlo s ikonou ---- */
  var openPop = null;

  function esc(t) {
    return String(t === null || t === undefined ? '' : t)
      .replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
  }

  function makeOpButton(sel, onPick) {
    if (sel.dataset.opBtn === '1') { return; }
    sel.dataset.opBtn = '1';
    sel.classList.add('hidden-native');

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'hx-op-btn';
    sel.parentNode.insertBefore(btn, sel);

    var pop = document.createElement('div');
    pop.className = 'hx-op-pop';
    pop.hidden = true;
    sel.parentNode.appendChild(pop);

    function icon() {
      var o = sel.options[sel.selectedIndex];
      var ic = o ? (o.getAttribute('data-icon') || 'filter') : 'filter';
      btn.innerHTML = '<i class="fa-solid fa-' + esc(ic) + '"></i>';
      btn.title = o ? o.textContent.trim() : '';
      /* Predvolené „obsahuje" sa nemá zvýrazňovať – je to bežný stav. */
      btn.classList.toggle('set', sel.value !== 'contains');
    }

    function build() {
      var h = '';
      Array.prototype.forEach.call(sel.options, function (o, i) {
        h += '<button type="button" data-i="' + i + '"'
           + (o.selected ? ' class="on"' : '') + '>'
           + '<i class="fa-solid fa-' + esc(o.getAttribute('data-icon') || 'filter') + '"></i> '
           + esc(o.textContent.trim()) + '</button>';
      });
      pop.innerHTML = h;
    }

    function open() {
      if (openPop && openPop !== close) { openPop(); }
      openPop = close;
      build();
      pop.hidden = false;
      fl.place();   // pripnuté k oknu – hlavička mriežky s posúvaním ponuku neoreže
    }

    function close() {
      pop.hidden = true;
      if (openPop === close) { openPop = null; }
    }

    btn.addEventListener('click', function (e) {
      e.preventDefault();
      pop.hidden ? open() : close();
    });

    pop.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-i]');
      if (!b) { return; }
      sel.selectedIndex = parseInt(b.getAttribute('data-i'), 10);
      icon();
      close();

      /* „je prázdne" a „nie je prázdne" nepotrebujú hodnotu – políčko
         sa vypne, nech je jasné, že sa už nič písať nemá. */
      var th = sel.closest('th');
      var idx = th ? Array.prototype.indexOf.call(th.parentNode.children, th) : -1;
      var fRow = th ? th.closest('thead').querySelector('tr.hx-gx-filters') : null;
      var inp = (fRow && idx >= 0 && fRow.children[idx])
        ? fRow.children[idx].querySelector('input, select') : null;
      var blank = sel.value === 'empty' || sel.value === 'full';
      if (inp) {
        inp.disabled = blank;
        if (blank) { inp.value = ''; }
      }
      if (onPick) { onPick(sel); } else { submit(); }
    });

    document.addEventListener('click', function (e) {
      if (!pop.hidden && !sel.parentNode.contains(e.target) && !pop.contains(e.target)) { close(); }
    });
    var fl = window.hxFloat(pop, btn, { gap: 1, minBelow: 300, matchWidth: false, maxHeight: 420, onAway: close });

    icon();
  }

  /* Klientska mriežka (grid.js) používa tie isté tlačidlá – len po výbere
     nič neodosiela, prefiltruje si načítané riadky sama. */
  window.hxOpButtons = makeOpButton;

  document.querySelectorAll('select.hx-gx-op').forEach(function (sel) {
    makeOpButton(sel, null);
  });

  /* ---- zrušenie celého filtra ---- */
  document.querySelectorAll('[data-grid-clear]').forEach(function (b) {
    b.addEventListener('click', function (e) {
      e.preventDefault();
      document.querySelectorAll('.hx-gx-filters [form="hxGridFilter"]').forEach(function (el) {
        el.value = '';
        el.disabled = false;
      });
      document.querySelectorAll('select.hx-gx-op').forEach(function (s) {
        s.value = 'contains';
      });
      submit();
    });
  });
}());
