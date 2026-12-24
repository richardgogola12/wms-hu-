/**
 * Prepínacie karty formulára (hx-sheet).
 *
 * Dlhý formulár – skladová karta má cez dvadsať políčok – sa rozdelí na
 * karty a na obrazovke je naraz jeden okruh údajov.
 *
 * Tri veci, ktoré musí vedieť, inak by karty formulár pokazili:
 *
 *   1. Povinné políčko na skrytej karte. Prehliadač naň nevie skočiť,
 *      a tak odoslanie ticho zamietne – človek klikne na Uložiť a
 *      nestane sa nič. Preto sa pri kontrole odhalí karta, na ktorej
 *      chyba je, políčko sa zameria a karta sa označí červeným.
 *   2. Obsah pridaný neskôr (modálne okno). Preto sa počúva na celom
 *      dokumente, nie na jednotlivých tlačidlách.
 *   3. Pamäť na poslednú kartu. Po uložení sa stránka načíta nanovo a
 *      človek by zakaždým skončil na prvej karte.
 */
(function () {
  'use strict';

  /** Obal karty, v ktorom prvok leží. */
  function sheetOf(el) {
    return el ? el.closest('.hx-sheet') : null;
  }

  function key(sheet) {
    return 'hxSheet:' + (sheet.getAttribute('data-sheet') || 'x');
  }

  /** Prepne na kartu daného mena. Vráti true, keď taká karta existuje. */
  function show(sheet, name, remember) {
    var tab = sheet.querySelector('[data-sheet-tab="' + name + '"]');
    if (!tab) { return false; }
    sheet.querySelectorAll('[data-sheet-tab]').forEach(function (t) {
      t.classList.toggle('active', t === tab);
    });
    sheet.querySelectorAll('[data-sheet-page]').forEach(function (p) {
      p.classList.toggle('active', p.getAttribute('data-sheet-page') === name);
    });
    if (remember !== false) {
      try { sessionStorage.setItem(key(sheet), name); } catch (e) { /* nevadí */ }
    }
    return true;
  }

  /** Meno karty, na ktorej prvok leží. */
  function pageOf(el) {
    var p = el.closest('[data-sheet-page]');
    return p ? p.getAttribute('data-sheet-page') : null;
  }

  /* ---------------- prepínanie ---------------- */
  document.addEventListener('click', function (e) {
    var tab = e.target.closest('[data-sheet-tab]');
    if (!tab) { return; }
    var sheet = sheetOf(tab);
    if (!sheet) { return; }
    e.preventDefault();
    show(sheet, tab.getAttribute('data-sheet-tab'));
  });

  /* Šípkami po lište, ako v Office. */
  document.addEventListener('keydown', function (e) {
    var tab = document.activeElement;
    if (!tab || !tab.hasAttribute || !tab.hasAttribute('data-sheet-tab')) { return; }
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') { return; }
    var sheet = sheetOf(tab);
    if (!sheet) { return; }
    var all = Array.prototype.slice.call(sheet.querySelectorAll('[data-sheet-tab]'));
    var i = all.indexOf(tab) + (e.key === 'ArrowRight' ? 1 : -1);
    if (i < 0 || i >= all.length) { return; }
    e.preventDefault();
    all[i].focus();
    show(sheet, all[i].getAttribute('data-sheet-tab'));
  });

  /* ---------------- chyby pri odoslaní ----------------
     Udalosť `invalid` nebublá, preto sa zachytáva vo fáze zachytávania
     na dokumente. Prvé neplatné políčko rozhodne, ktorá karta sa
     ukáže – prehliadač ich hlási v poradí, v akom sú vo formulári. */
  var revealed = null;

  document.addEventListener('invalid', function (e) {
    var el = e.target;
    var sheet = sheetOf(el);
    if (!sheet) { return; }
    var name = pageOf(el);
    if (!name) { return; }

    var tab = sheet.querySelector('[data-sheet-tab="' + name + '"]');
    if (tab) { tab.classList.add('bad'); }

    /* Skryté políčko prehliadač nezameria a hlášku nemá kam ukázať –
       kartu preto odhalíme ešte predtým, než to skúsi. */
    if (revealed !== sheet) {
      revealed = sheet;
      show(sheet, name, false);
      setTimeout(function () {
        try { el.focus(); } catch (err) { /* nevadí */ }
        revealed = null;
      }, 0);
    }
  }, true);

  /* Keď sa políčko opraví, červené označenie karty zmizne. */
  document.addEventListener('input', function (e) {
    var sheet = sheetOf(e.target);
    if (!sheet || !e.target.checkValidity) { return; }
    sheet.querySelectorAll('[data-sheet-tab].bad').forEach(function (t) {
      var page = sheet.querySelector(
        '[data-sheet-page="' + t.getAttribute('data-sheet-tab') + '"]');
      if (!page) { return; }
      var bad = Array.prototype.slice
        .call(page.querySelectorAll('input, select, textarea'))
        .some(function (f) { return f.willValidate && !f.checkValidity(); });
      t.classList.toggle('bad', bad);
    });
  });

  /* ---------------- obnova poslednej karty ---------------- */
  function restore(root) {
    (root || document).querySelectorAll('.hx-sheet').forEach(function (sheet) {
      var n;
      try { n = sessionStorage.getItem(key(sheet)); } catch (e) { return; }
      if (n) { show(sheet, n, false); }
    });
  }

  document.addEventListener('DOMContentLoaded', function () { restore(document); });

  /* Formulár v modálnom okne príde až potom – okno si zavolá samo. */
  window.hxSheetRestore = restore;
}());
