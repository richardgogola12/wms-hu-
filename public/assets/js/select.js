/**
 * Vyhľadávací combobox – to, čo robí Select2, ale bez jQuery.
 *
 * Projekt sa nasadzuje rozbalením archívu a nemá ani Composer, ani
 * balíčkovač. Select2 by so sebou ťahal jQuery a dve ďalšie knižnice,
 * ktoré by bolo treba verzovať a aktualizovať. Toto je tridsať riadkov
 * logiky navyše a správa sa rovnako: písaním sa hľadá, šípky posúvajú,
 * Enter vyberie, Esc zatvorí.
 *
 * Použitie: na `<select>` stačí trieda `hx-sel`, alebo nič – všetky
 * výbery s viac ako ôsmimi možnosťami sa prepnú samy. Pôvodný `<select>`
 * zostáva v stránke (skrytý), takže formulár sa odosiela presne ako
 * predtým a nič v PHP sa meniť nemusí.
 *
 * Na zoznamy, ktoré majú tisíce položiek (tovar), je samostatný
 * našepkávač v app.js – ten sa pýta servera a nenačítava všetko naraz.
 */
(function () {
  'use strict';

  var MIN_OPTIONS = 8;   // kratší zoznam sa prehľadne číta aj bez hľadania
  var openOne = null;    // naraz je otvorený najviac jeden

  function esc(t) {
    return String(t === null || t === undefined ? '' : t)
      .replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
  }

  /** Bez diakritiky a malými písmenami – aby „vrut" našlo aj „Vŕtaný". */
  function fold(s) {
    return String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  }

  /**
   * To isté, ale aj s mapou „znak bez diakritiky → znak v pôvodnom texte".
   * Bez nej by sa zvýraznenie nájdeného kúska posunulo všade, kde má slovo
   * dĺžeň alebo mäkčeň: „Vŕtaný" má po rozklade o znak viac než „vrtany".
   */
  function foldMap(s) {
    var out = '', map = [], i, j, f;
    for (i = 0; i < s.length; i++) {
      f = fold(s.charAt(i));
      for (j = 0; j < f.length; j++) { map.push(i); }
      out += f;
    }
    map.push(s.length);
    return { t: out, map: map };
  }

  /** Vráti text s nájdeným kúskom v &lt;b&gt;. */
  function mark(text, q) {
    if (!q) { return esc(text); }
    var fm = foldMap(text);
    var k  = fm.t.indexOf(q);
    if (k < 0) { return esc(text); }
    var a = fm.map[k];
    var b = fm.map[k + q.length] !== undefined ? fm.map[k + q.length] : text.length;
    return esc(text.slice(0, a))
         + '<b class="hx-sel-hit">' + esc(text.slice(a, b)) + '</b>'
         + esc(text.slice(b));
  }

  function enhance(sel) {
    if (sel.dataset.hxSel === '1' || sel.multiple || sel.disabled) { return; }
    sel.dataset.hxSel = '1';

    var wrap = document.createElement('div');
    wrap.className = 'hx-sel-wrap';
    sel.parentNode.insertBefore(wrap, sel);
    wrap.appendChild(sel);
    sel.classList.add('hx-sel-native');

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'hx-sel-btn form-select';
    btn.setAttribute('aria-haspopup', 'listbox');
    btn.setAttribute('aria-expanded', 'false');
    wrap.appendChild(btn);

    var pop = document.createElement('div');
    pop.className = 'hx-sel-pop';
    pop.hidden = true;
    pop.innerHTML = '<div class="hx-sel-find">'
      + '<i class="fa-solid fa-magnifying-glass"></i>'
      + '<input type="text" autocomplete="off" spellcheck="false" placeholder="Hľadať…">'
      + '<button type="button" class="hx-sel-clear" tabindex="-1" title="Vymazať hľadanie">'
      + '<i class="fa-solid fa-xmark"></i></button>'
      + '</div><div class="hx-sel-list" role="listbox"></div>'
      + '<div class="hx-sel-foot"></div>';
    wrap.appendChild(pop);

    /* Vzdialený zoznam (data-remote="products"): možnosti sa nenačítavajú
       všetky do stránky (pri 100 000 kartách by mala megabajty), ale
       hľadajú sa na serveri. V <select> sú len vybrané + výsledky hľadania. */
    var remote = sel.getAttribute('data-remote') || '';
    /* Krátky zoznam sa prehľadne prečíta aj bez políčka na hľadanie. */
    if (sel.options.length < MIN_OPTIONS && !remote) { pop.classList.add('nofind'); }

    var find = pop.querySelector('input');
    var list = pop.querySelector('.hx-sel-list');
    var foot = pop.querySelector('.hx-sel-foot');
    var at = -1;
    var shown = [];
    var fl = null;   // plávajúci zoznam – nastaví sa, keď je pole v stránke

    function label() {
      var o = sel.options[sel.selectedIndex];
      var t = o ? o.textContent.trim() : '';
      btn.innerHTML = t
        ? esc(t)
        : '<span class="hx-sel-ph">' + esc(sel.getAttribute('data-placeholder') || '— vyberte —') + '</span>';
      btn.classList.toggle('empty', !t || !sel.value);
      /* Povinný výber bez hodnoty má vyzerať ako prázdne povinné pole. */
      btn.classList.toggle('is-invalid', sel.required && !sel.value);
    }

    function draw() {
      var q = fold(find.value.trim());
      shown = [];

      /** Jeden riadok zoznamu; vráti '' keď sa položka do hľadania netrafí. */
      function row(o) {
        var t = o.textContent.trim();
        if (q && !remote && fold(t).indexOf(q) === -1) { return ''; }
        var i = Array.prototype.indexOf.call(sel.options, o);
        shown.push(i);
        return '<div class="hx-sel-opt' + (o.selected ? ' on' : '')
             + (o.disabled ? ' off' : '') + '" data-i="' + i + '" role="option">'
             + (o.selected ? '<i class="fa-solid fa-check"></i>' : '<i></i>')
             + '<span>' + mark(t, q) + '</span></div>';
      }

      /* Skupiny (optgroup) zostávajú skupinami – zoznam sa inak zlepí
         do jednej kopy a stratí sa, čo k čomu patrí. */
      var h = '';
      Array.prototype.forEach.call(sel.children, function (node) {
        if (node.tagName === 'OPTGROUP') {
          var inner = '';
          Array.prototype.forEach.call(node.children, function (o) { inner += row(o); });
          if (inner) {
            h += '<div class="hx-sel-grp">' + esc(node.label) + '</div>' + inner;
          }
        } else if (node.tagName === 'OPTION') {
          h += row(node);
        }
      });
      list.innerHTML = h || '<div class="hx-sel-none">Nič sa nenašlo</div>';

      /* Pätička hovorí, koľko z koľkých je vidieť – pri dlhom zozname sa
         inak nedá odhadnúť, či hľadanie ešte niečo zúžilo. */
      var total = sel.options.length;
      foot.textContent = q
        ? shown.length + ' z ' + total
        : total + ' ' + (total === 1 ? 'položka' : (total < 5 ? 'položky' : 'položiek'));
      pop.classList.toggle('has-q', find.value.trim() !== '');

      at = shown.length ? 0 : -1;
      /* Po otvorení bez hľadania stojí kurzor na tom, čo je vybrané. */
      if (!q) {
        var k = shown.indexOf(sel.selectedIndex);
        if (k >= 0) { at = k; }
      }
      cursor();
    }

    function cursor() {
      var opts = list.querySelectorAll('.hx-sel-opt');
      opts.forEach(function (el, k) { el.classList.toggle('at', k === at); });
      if (at >= 0 && opts[at]) { opts[at].scrollIntoView({ block: 'nearest' }); }
    }

    function open() {
      if (openOne && openOne !== close) { openOne(); }
      openOne = close;
      pop.hidden = false;
      btn.setAttribute('aria-expanded', 'true');
      wrap.classList.add('open');
      find.value = '';
      draw();
      /* Na dotykovom displeji by klávesnica prekryla zoznam.
         preventScroll: v tabuľke by prehliadač inak posunul celý zoznam
         tak, aby bolo vidieť políčko hľadania, a riadky by zmizli hore. */
      if (!('ontouchstart' in window)) { find.focus({ preventScroll: true }); }
      /* Zoznam sa roztiahne na to, čo je na obrazovke voľné, a keď je dole
         málo miesta, vyskočí nahor. Pevná výška by ho na nízkom okne
         odrezala a používateľ by o spodných položkách nevedel. */
      /* Zoznam je pripnutý k oknu (hxFloat) – panel, tabuľka ani okno
         s posúvaním ho neorežú. Výška sa prispôsobí voľnému miestu
         a keď je dole málo miesta, vyskočí nahor. */
      fl.place();
    }

    function close() {
      pop.hidden = true;
      btn.setAttribute('aria-expanded', 'false');
      wrap.classList.remove('open');
      if (openOne === close) { openOne = null; }
    }

    function pick(i) {
      if (i < 0 || !sel.options[i] || sel.options[i].disabled) { return; }
      sel.selectedIndex = i;
      /* Stránky počúvajú na change pôvodného prvku – musí doraziť. */
      sel.dispatchEvent(new Event('change', { bubbles: true }));
      label();
      close();
      btn.focus();
    }

    btn.addEventListener('click', function (e) {
      e.preventDefault();
      pop.hidden ? open() : close();
    });
    btn.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        open();
        return;
      }
      /* Písmeno rovno otvorí a začne hľadať – tak sa správa výber všade
         inde a prsty to robia samy. */
      if (e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey) {
        open();
        find.value = e.key;
        if (remote) { remoteSearch(); } else { draw(); }
        e.preventDefault();
      }
    });

    pop.querySelector('.hx-sel-clear').addEventListener('click', function () {
      find.value = '';
      draw();
      find.focus();
    });

    list.addEventListener('click', function (e) {
      var o = e.target.closest('.hx-sel-opt');
      if (o) { pick(parseInt(o.getAttribute('data-i'), 10)); }
    });
    list.addEventListener('mousemove', function (e) {
      var o = e.target.closest('.hx-sel-opt');
      if (!o) { return; }
      var opts = Array.prototype.slice.call(list.querySelectorAll('.hx-sel-opt'));
      at = opts.indexOf(o);
      cursor();
    });

    var rTimer = null, rSeq = 0;
    function remoteSearch() {
      var q = find.value.trim();
      clearTimeout(rTimer);
      if (q.length < (remote === 'locations' ? 1 : 2)) {
        draw();
        foot.textContent = remote === 'locations' ? 'Zadajte začiatok kódu lokácie' : 'Zadajte aspoň 2 znaky kódu, názvu alebo EAN';
        return;
      }
      rTimer = setTimeout(function () {
        var my = ++rSeq;
        var wh = encodeURIComponent(sel.getAttribute('data-warehouse') || '0');
        fetch(remote === 'locations'
                ? 'index.php?p=api&act=locsearch&q=' + encodeURIComponent(q) + '&wh=' + wh
                : 'api/product_search.php?q=' + encodeURIComponent(q) + '&wh=' + wh,
              { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (r) { return r.ok ? r.json() : { items: [] }; })
          .then(function (j) {
            if (my !== rSeq) { return; }
            var keep = sel.options[sel.selectedIndex];
            Array.prototype.slice.call(sel.options).forEach(function (o) {
              if (o !== keep && o.value !== '0' && o.value !== '') { o.remove(); }
            });
            (j.items || []).forEach(function (it) {
              if (keep && String(keep.value) === String(it.id)) { return; }
              var o = document.createElement('option');
              o.value = String(it.id);
              o.textContent = it.code + (it.name ? ' – ' + it.name : '');
              o.setAttribute('data-price', it.sale || '');
              o.setAttribute('data-unit', it.unit || '');
              sel.appendChild(o);
            });
            draw();
          })
          .catch(function () { foot.textContent = 'Hľadanie zlyhalo – skúste znova'; });
      }, 250);
    }
    find.addEventListener('input', remote ? remoteSearch : draw);
    find.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); at = Math.min(at + 1, shown.length - 1); cursor(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); at = Math.max(at - 1, 0); cursor(); }
      else if (e.key === 'Enter') { e.preventDefault(); if (at >= 0) { pick(shown[at]); } }
      else if (e.key === 'Escape') { e.preventDefault(); close(); btn.focus(); }
      else if (e.key === 'Tab') { close(); }
    });

    document.addEventListener('click', function (e) {
      if (!pop.hidden && !wrap.contains(e.target) && !pop.contains(e.target)) { close(); }
    });
    fl = window.hxFloat(pop, btn, { scrollEl: list, chrome: 76, minBelow: 220, onAway: close });

    /* Keď stránka zmení výber skriptom (napr. doplní jednotky po výbere
       tovaru), tlačidlo to musí ukázať. */
    sel.addEventListener('change', label);
    sel.addEventListener('hx-sel-refresh', function () { label(); if (!pop.hidden) { draw(); } });

    label();
  }

  /** Prejde stránku a prepne, čo sa oplatí. */
  function scan(root) {
    (root || document).querySelectorAll('select').forEach(function (sel) {
      if (sel.classList.contains('hx-sel-skip') || sel.closest('.hx-sel-wrap')) { return; }
      if (sel.classList.contains('hx-sel') || sel.options.length >= MIN_OPTIONS) {
        enhance(sel);
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () { scan(document); });

  /* Obsah pridaný neskôr (riadky dokladu, modálne okná) sa prepne tiež. */
  window.hxSelectScan = scan;
}());
