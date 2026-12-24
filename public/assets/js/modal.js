/**
 * Editácia v modálnom okne.
 *
 * Nerobí sa to tak, že by každá obrazovka dostala vlastné okno –
 * to by znamenalo napísať všetko dvakrát a rozísť sa pri prvej zmene.
 * Namiesto toho sa otvorí tá istá stránka, len bez hlavičky, stromu
 * a pätičky (`frag=1`), a jej obsah sa vloží do okna.
 *
 * Beží teda rovnaký PHP kód, rovnaká kontrola vstupov aj rovnaké
 * poradie krokov. Keď je prehliadač bez skriptu alebo niečo zlyhá,
 * odkaz sa otvorí po starom ako celá stránka – nič sa nestratí.
 *
 * Priebeh:
 *   1. klik na odkaz s `data-modal` → stiahne sa útržok
 *   2. formulár v okne sa odošle cez fetch s `__frag=1`
 *   3. PHP po uložení „presmeruje" – v útržku to vráti adresu v JSON
 *   4. skript okno zavrie a zoznam načíta znova, aby bolo vidieť zmenu
 *
 * Keď PHP namiesto presmerovania vráti znova formulár (zle vyplnené
 * políčko), okno zostane otvorené aj s hláškou – presne ako na
 * samostatnej stránke.
 */
(function () {
  'use strict';

  var box = null;
  var busy = false;

  function build() {
    if (box) { return box; }
    box = document.createElement('div');
    box.className = 'hx-modal';
    box.id = 'hxEditModal';
    box.hidden = true;
    box.innerHTML =
      '<div class="hx-modal-box" style="width:min(1000px,96vw)">' +
        '<div class="hx-modal-head">' +
          '<i class="fa-solid fa-pen-to-square"></i> <span class="t">Úprava</span>' +
          '<button type="button" class="hx-modal-x" data-modal-close title="Zavrieť (Esc)">&times;</button>' +
        '</div>' +
        '<div class="hx-modal-body"><div class="hx-modal-load">Načítavam…</div></div>' +
      '</div>';
    document.body.appendChild(box);

    box.addEventListener('click', function (e) {
      if (e.target === box || e.target.closest('[data-modal-close]')) { close(); }
    });
    return box;
  }

  function body() { return build().querySelector('.hx-modal-body'); }

  function open(title) {
    build();
    box.querySelector('.t').textContent = title || 'Úprava';
    box.hidden = false;
    document.body.classList.add('hx-modal-on');
  }

  function close() {
    if (!box) { return; }
    box.hidden = true;
    document.body.classList.remove('hx-modal-on');
    body().innerHTML = '<div class="hx-modal-load">Načítavam…</div>';
  }

  /** Doplní do adresy frag=1. */
  function fragUrl(u) {
    return u + (u.indexOf('?') === -1 ? '?' : '&') + 'frag=1';
  }

  /** Vloží útržok do okna a oživí, čo v ňom potrebuje skript. */
  function fill(html) {
    /* Stránka môže mať v útržku viac než formulár – napríklad číselník
       ukazuje vedľa seba zoznam aj formulár. Keď označí, čo patrí do
       okna (`data-frag`), vezme sa len tá časť. */
    var tmp = document.createElement('div');
    tmp.innerHTML = html;
    var part = tmp.querySelector('[data-frag]');
    body().innerHTML = part ? part.innerHTML : html;

    /* Skripty vložené cez innerHTML prehliadač nespustí. Formulár, ktorý
       si niečo dopĺňa sám – napríklad blokovanie zásoby, kde výber
       riadka naplní skryté políčka – by potom odoslal prázdne hodnoty a
       uloženie by zamietlo. Preto sa každý skript vloží znovu ako nový
       prvok; vtedy sa spustí. */
    Array.prototype.forEach.call(body().querySelectorAll('script'), function (old) {
      var s = document.createElement('script');
      Array.prototype.forEach.call(old.attributes, function (a) {
        s.setAttribute(a.name, a.value);
      });
      s.textContent = old.textContent;
      old.parentNode.replaceChild(s, old);
    });

    /* Vyhľadávacie comboboxy, prepínacie karty a dátumy v okne musia
       fungovať rovnako ako na stránke. */
    if (window.hxSelectScan) { window.hxSelectScan(body()); }
    if (window.hxSheetRestore) { window.hxSheetRestore(body()); }
    var f = body().querySelector('input:not([type=hidden]), select, textarea');
    if (f) { try { f.focus(); } catch (e) { /* nevadí */ } }
  }

  function load(url, title) {
    open(title);
    fetch(fragUrl(url), { headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
      .then(fill)
      .catch(function () {
        /* Keď sa útržok nepodarí stiahnuť, otvoríme stránku po starom –
           lepšie než nechať používateľa stáť pred prázdnym oknom. */
        window.location.href = url;
      });
  }

  /**
   * Čo robiť po tom, ako PHP „presmerovalo".
   *
   * Keď uloženie neprešlo, PHP posiela používateľa späť na formulár.
   * V okne to znamená, že okno má zostať otvorené a ukázať, čo je zle –
   * nie zavrieť sa a nechať človeka hádať. Rozlíši sa to podľa hlášky:
   * `danger` alebo `warning` je zamietnutie, čokoľvek iné je úspech.
   */
  function after(target, flashes) {
    var bad = (flashes || []).some(function (f) {
      return f && (f.type === 'danger' || f.type === 'warning');
    });

    if (bad && target) {
      /* Znova načítame ten istý formulár – aj s hláškou navrchu. */
      fetch(fragUrl(target), { headers: { 'X-Requested-With': 'fetch' } })
        .then(function (r) { return r.ok ? r.text() : Promise.reject(); })
        .then(function (html) {
          fill(html);
          showFlash(flashes);
        })
        .catch(function () { window.location.href = target; });
      return;
    }

    close();
    /* Pri úspechu stačí zoznam načítať znova. Keď nás PHP posiela na
       inú obrazovku (z nového dokladu na jeho detail), ideme tam. */
    var base = window.location.href.split('#')[0];
    var goesElsewhere = target && base.indexOf(target.split('&')[0]) === -1;
    if (goesElsewhere) {
      window.location.href = target;
    } else {
      window.location.reload();
    }
  }

  /** Vypíše hlášky navrch okna. */
  function showFlash(flashes) {
    if (!flashes || !flashes.length) { return; }
    var wrap = document.createElement('div');
    flashes.forEach(function (f) {
      var d = document.createElement('div');
      d.className = 'hx-alert alert alert-' + (f.type || 'info');
      d.textContent = f.msg ? String(f.msg).replace(/<[^>]*>/g, '') : '';
      wrap.appendChild(d);
    });
    body().insertBefore(wrap, body().firstChild);
  }

  /* ---------------- otvorenie ---------------- */
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-modal]');
    if (!a) { return; }
    /* Ctrl/stredné tlačidlo nech otvorí v novej karte ako obyčajný odkaz. */
    if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) { return; }
    e.preventDefault();
    load(a.getAttribute('href'), a.getAttribute('data-modal') || a.getAttribute('title'));
  });

  /* ---------------- odoslanie formulára z okna ---------------- */
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!box || box.hidden || !box.contains(form)) { return; }
    e.preventDefault();
    if (busy) { return; }
    busy = true;

    var fd = new FormData(form);
    /* Tlačidlo, ktorým sa odoslalo, nesie niekedy akciu – FormData ho
       samo nepridá. */
    var sub = form.querySelector('button[type=submit]:focus, input[type=submit]:focus')
           || document.activeElement;
    if (sub && sub.name && form.contains(sub)) { fd.append(sub.name, sub.value || '1'); }
    fd.append('__frag', '1');

    var action = form.getAttribute('action') || window.location.href;
    var btns = form.querySelectorAll('button, input[type=submit]');
    btns.forEach(function (b) { b.disabled = true; });

    fetch(action, { method: (form.method || 'POST').toUpperCase(), body: fd })
      .then(function (r) {
        var ct = r.headers.get('content-type') || '';
        return r.text().then(function (t) { return { ct: ct, t: t }; });
      })
      .then(function (res) {
        busy = false;
        if (res.ct.indexOf('application/json') !== -1) {
          var d = {};
          try { d = JSON.parse(res.t); } catch (err) { /* nečakané */ }
          if (d.redirect) {
            /* Hlášky si prenesieme do ďalšej stránky cez adresu – session
               ich už vydala sem a druhýkrát by neprišli. */
            after(d.redirect, d.flash);
            return;
          }
        }
        /* Vrátil sa znova formulár – zle vyplnené políčko. Okno zostáva. */
        fill(res.t);
      })
      .catch(function () {
        busy = false;
        btns.forEach(function (b) { b.disabled = false; });
        alert('Uloženie zlyhalo – spojenie so serverom sa prerušilo. Skúste znova.');
      });
  });

  /* ---------------- klávesnica ---------------- */
  document.addEventListener('keydown', function (e) {
    if (!box || box.hidden) { return; }
    if (e.key === 'Escape') {
      /* Otvorený výber v comboboxe si Esc zoberie pre seba. */
      if (document.querySelector('.hx-sel-wrap.open')) { return; }
      e.preventDefault();
      close();
    }
  });

  window.hxModal = { open: load, close: close };
}());
