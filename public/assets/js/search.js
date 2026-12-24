/* =====================================================================
   RÝCHLE HĽADANIE (Ctrl+K)
   Jedno políčko pre celý systém: tovar, doklady, objednávky, partneri,
   lokácie v pracovnom sklade, inventúry, zásielky, reklamácie.
   Šípky hore/dole vyberajú, Enter otvorí, Esc zavrie.
   Výsledky vracia server (api&act=search) – len z vlastnej firmy
   a len to, na čo má používateľ právo.
   ===================================================================== */
(function () {
  'use strict';
  var btn = document.getElementById('hxFindOpen');
  if (!btn) { return; }

  var box, input, list, status, timer = null, seq = 0, items = [], at = -1, lastFocus = null;

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function build() {
    box = document.createElement('div');
    box.className = 'hx-find';
    box.hidden = true;
    box.innerHTML =
      '<div class="hx-find-dlg" role="dialog" aria-modal="true" aria-label="Hľadať v systéme">' +
        '<div class="hx-find-in"><i class="fa-solid fa-magnifying-glass"></i>' +
          '<input type="search" autocomplete="off" spellcheck="false" ' +
          'placeholder="Kód alebo názov tovaru, číslo dokladu, partner, lokácia…" ' +
          'role="combobox" aria-expanded="true" aria-controls="hxFindList" aria-autocomplete="list">' +
          '<kbd>Esc</kbd></div>' +
        '<div class="hx-find-list" id="hxFindList" role="listbox"></div>' +
        '<div class="hx-find-foot"><span><kbd>↑</kbd><kbd>↓</kbd> výber</span>' +
          '<span><kbd>Enter</kbd> otvoriť</span><span><kbd>Ctrl</kbd>+<kbd>Enter</kbd> v novej karte</span></div>' +
      '</div>';
    document.body.appendChild(box);
    input = box.querySelector('input');
    list = box.querySelector('.hx-find-list');

    box.addEventListener('mousedown', function (e) {
      if (e.target === box) { close(); }
    });
    input.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(run, 160);
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
      else if (e.key === 'Enter') {
        e.preventDefault();
        if (at >= 0 && items[at]) { go(items[at].url, e.ctrlKey || e.metaKey); }
      } else if (e.key === 'Escape') { e.preventDefault(); close(); }
    });
    list.addEventListener('mousemove', function (e) {
      var a = e.target.closest('[data-i]');
      if (a) { select(+a.getAttribute('data-i'), false); }
    });
    hint();
  }

  function hint(text) {
    list.innerHTML = '<div class="hx-find-empty">' + esc(text ||
      'Začnite písať – stačia 2 znaky. Hľadá sa v tovare, dokladoch, objednávkach, ' +
      'partneroch, lokáciách, inventúrach, zásielkach a reklamáciách.') + '</div>';
    items = []; at = -1;
  }

  function run() {
    var q = input.value.trim();
    if (q.length < 2) { hint(); return; }
    var my = ++seq;
    list.setAttribute('aria-busy', 'true');
    fetch('index.php?p=api&act=search&q=' + encodeURIComponent(q), {
      credentials: 'same-origin', headers: { 'Accept': 'application/json' }
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (my !== seq) { return; }
      list.removeAttribute('aria-busy');
      render(d.groups || [], q);
    }).catch(function () {
      if (my === seq) { hint('Hľadanie sa nepodarilo – skúste to znova.'); }
    });
  }

  function mark(text, q) {
    var t = String(text), i = t.toLowerCase().indexOf(q.toLowerCase());
    if (i < 0) { return esc(t); }
    return esc(t.slice(0, i)) + '<mark>' + esc(t.slice(i, i + q.length)) + '</mark>' + esc(t.slice(i + q.length));
  }

  function render(groups, q) {
    items = [];
    if (!groups.length) { hint('Nič sa nenašlo pre „' + q + '“.'); return; }
    var html = '';
    groups.forEach(function (g) {
      html += '<div class="hx-find-group">' + esc(g.title) + '</div>';
      g.items.forEach(function (it) {
        var i = items.length;
        items.push(it);
        html += '<a class="hx-find-item" role="option" id="hxFindOpt' + i + '" data-i="' + i + '" href="' + esc(it.url) + '">' +
          '<i class="fa-solid fa-' + esc(g.icon) + '"></i>' +
          '<span class="hx-find-t">' + mark(it.label, q) + '</span>' +
          (it.sub ? '<span class="hx-find-s">' + esc(it.sub) + '</span>' : '') + '</a>';
      });
    });
    list.innerHTML = html;
    select(0, false);
  }

  function select(i, scroll) {
    if (!items.length) { return; }
    at = (i + items.length) % items.length;
    var all = list.querySelectorAll('.hx-find-item');
    all.forEach(function (a, k) { a.classList.toggle('on', k === at); a.setAttribute('aria-selected', k === at ? 'true' : 'false'); });
    input.setAttribute('aria-activedescendant', 'hxFindOpt' + at);
    if (scroll !== false && all[at]) { all[at].scrollIntoView({ block: 'nearest' }); }
  }

  function move(d) { select(at + d, true); }

  function go(url, newTab) {
    if (newTab) { window.open(url, '_blank'); return; }
    window.location.href = url;
  }

  function open() {
    if (!box) { build(); }
    lastFocus = document.activeElement;
    box.hidden = false;
    document.body.classList.add('hx-find-open');
    input.focus();
    input.select();
  }

  function close() {
    if (!box || box.hidden) { return; }
    box.hidden = true;
    document.body.classList.remove('hx-find-open');
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }

  btn.addEventListener('click', open);
  document.addEventListener('keydown', function (e) {
    var k = (e.key || '').toLowerCase();
    if ((e.ctrlKey || e.metaKey) && !e.altKey && k === 'k') {
      e.preventDefault();
      if (box && !box.hidden) { close(); } else { open(); }
    }
    /* „/" mimo políčka otvorí hľadanie – ako na mnohých weboch. */
    if (k === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
      var t = e.target, tag = (t && t.tagName) || '';
      if (!/^(INPUT|TEXTAREA|SELECT)$/.test(tag) && !(t && t.isContentEditable)) {
        e.preventDefault(); open();
      }
    }
  });
})();
