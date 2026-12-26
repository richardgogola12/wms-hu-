/* ===================================================================
   WMS TERMINÁL – JS
   - skenovanie pripojenou čítačkou (klávesnicový režim)
   - skenovanie kamerou cez knižnicu html5-qrcode
   - zvuková a vibračná odozva, zadávanie množstva
   =================================================================== */
(function () {
  'use strict';

  /* ============================ ODOZVA ============================ */
  var actx = null;
  function tone(freq, ms, vol) {
    try {
      if (!actx) actx = new (window.AudioContext || window.webkitAudioContext)();
      if (actx.state === 'suspended') actx.resume();
      var o = actx.createOscillator(), g = actx.createGain();
      o.type = 'square';
      o.frequency.value = freq;
      g.gain.value = vol === undefined ? 0.07 : vol;
      o.connect(g); g.connect(actx.destination);
      o.start(); o.stop(actx.currentTime + ms / 1000);
    } catch (e) { /* zvuk nie je kritický */ }
  }
  function buzz(p) { if (navigator.vibrate) { try { navigator.vibrate(p); } catch (e) {} } }

  /* V aplikácii pre Android pípa a vibruje telefón sám (spoľahlivejšie
     než zvuk z webu, funguje aj pri stlmenom médiu). */
  var nat = window.WMSNative || null;
  function natFb(t) { try { nat.feedback(t); return true; } catch (e) { return false; } }
  var fb = {
    ok:   function () { if (nat && natFb('ok')) return; tone(1760, 70); buzz(45); },
    err:  function () { if (nat && natFb('err')) return; tone(300, 140); setTimeout(function () { tone(230, 200); }, 150); buzz([90, 70, 160]); },
    warn: function () { if (nat && natFb('warn')) return; tone(950, 110); buzz([50, 50, 50]); },
    tap:  function () { tone(1400, 22, 0.035); }
  };
  window.scFeedback = fb;

  var flash = document.querySelector('[data-flash]');
  if (flash && fb[flash.getAttribute('data-flash')]) {
    fb[flash.getAttribute('data-flash')]();
  }

  /* ====================== SKENOVACIE POLE ====================== */
  var input = document.querySelector('[data-scan-input]');
  var form  = input ? input.form : null;

  function submitCode(value) {
    if (!input || !form) return;
    if (form.dataset.sent === '1') return;   // odosielanie už beží – ďalší sken ignoruj
    var v = String(value || '').trim();
    if (v === '') return;
    input.value = v;
    form.dataset.sent = '1';
    form.submit();
  }
  window.scSubmitCode = submitCode;

  /* Kód z hardvérovej čítačky, ktorú aplikácia pre Android prijme
     ako systémovú správu (Zebra DataWedge, Honeywell, Urovo, Newland…).
     Čítačky v režime klávesnice píšu priamo do poľa a toto nepotrebujú. */
  window.wmsScan = function (code) {
    code = String(code || '').replace(/[\r\n]+$/, '');
    if (!code) return;
    if (input && form) { submitCode(code); return; }
    var a = document.activeElement;
    if (a && a.tagName === 'INPUT' && !a.readOnly && a.type !== 'hidden') {
      a.value = code;
      if (a.form) { if (a.form.requestSubmit) { a.form.requestSubmit(); } else { a.form.submit(); } }
      return;
    }
    fb.warn();
  };

  /* Nastavenia aplikácie (adresa servera, čítačka) – len v aplikácii. */
  if (nat) {
    document.querySelectorAll('[data-app-settings]').forEach(function (b) {
      b.hidden = false;
      b.addEventListener('click', function () { try { nat.openSettings(); } catch (e) {} });
    });
  }

  if (input) {
    // fokus drží čítačku funkčnú bez ťukania do poľa
    var refocus = function () {
      if (document.querySelector('.sc-cam:not([hidden])')) return;
      var a = document.activeElement;
      if (a && a !== document.body && a.matches('input,select,textarea,button,a')) return;
      try { input.focus(); } catch (e) {}
    };
    setTimeout(function () { input.focus(); input.select(); }, 80);
    setInterval(refocus, 1200);
    document.addEventListener('click', function (e) {
      if (e.target.closest('a,button,input,select,textarea')) return;
      refocus();
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); submitCode(input.value); }
    });
  }

  /* ===================================================================
     ODOLNOSŤ VOČI VÝPADKU SIGNÁLU

     V hale bývajú hluché miesta. Formuláre označené data-queue sa pri
     strate spojenia neodošlú naprázdno – uložia sa do fronty v zariadení
     a odošlú sa samy, len čo je signál späť. Každý sken nesie jednorazový
     token, takže ani opakované odoslanie sa nezapočíta dvakrát.
     =================================================================== */
  var QKEY = 'wms_scan_queue';

  function qLoad() {
    try { return JSON.parse(localStorage.getItem(QKEY) || '[]'); } catch (e) { return []; }
  }
  function qSave(q) {
    try { localStorage.setItem(QKEY, JSON.stringify(q)); } catch (e) {}
  }
  function qPush(item) { var q = qLoad(); q.push(item); qSave(q); paintNet(); }

  var netBar = document.getElementById('scNet');
  function paintNet() {
    if (!netBar) return;
    var n = qLoad().length;
    var off = !navigator.onLine;
    netBar.hidden = !off && n === 0;
    netBar.className = 'sc-net ' + (off ? 'off' : (n ? 'wait' : 'ok'));
    netBar.textContent = off
      ? (n ? '\u26A0 Bez signálu – uložené skeny: ' + n : '\u26A0 Bez signálu – skeny sa uložia a odošlú neskôr')
      : (n ? '\u21BB Odosielam uložené skeny (' + n + ')…' : '\u2713 Spojenie obnovené');
    if (!off && n === 0) {
      setTimeout(function () { if (netBar) netBar.hidden = true; }, 2500);
    }
  }

  var flushing = false;
  function qFlush() {
    if (flushing || !navigator.onLine) return;
    var q = qLoad();
    if (!q.length) { paintNet(); return; }
    flushing = true;
    paintNet();

    var item = q[0];
    var body = new URLSearchParams();
    Object.keys(item.data).forEach(function (k) { body.append(k, item.data[k]); });

    fetch(item.url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
      credentials: 'same-origin',
      redirect: 'follow'
    }).then(function (res) {
      if (!res.ok) throw new Error('server');
      q = qLoad(); q.shift(); qSave(q);
      flushing = false;
      if (q.length) { qFlush(); }
      else { paintNet(); fb.ok(); location.reload(); }
    }).catch(function () {
      flushing = false;
      paintNet();
      setTimeout(qFlush, 5000);   // skúsime znova o chvíľu
    });
  }

  document.querySelectorAll('form[data-queue]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (navigator.onLine) return;          // spojenie je, odošli bežne
      e.preventDefault();
      var data = {};
      new FormData(f).forEach(function (v, k) { data[k] = v; });
      qPush({ url: f.getAttribute('action') || location.href, data: data });
      f.dataset.sent = '';
      fb.warn();
      var inp = f.querySelector('[data-scan-input]');
      if (inp) { inp.value = ''; inp.focus(); }
      var qi = f.querySelector('[data-qty]');
      if (qi) { history.back(); }
    });
  });

  window.addEventListener('online', function () { paintNet(); qFlush(); });
  window.addEventListener('offline', paintNet);
  paintNet();
  if (navigator.onLine && qLoad().length) { qFlush(); }

  /* ===================================================================
     ČÍSELNÉ SKRATKY V MENU
     Čítačky majú fyzickú klávesnicu, takže voľbu menu má ísť vybrať
     stlačením jej čísla. Mimo menu a pri písaní do poľa sa nič nedeje.
     =================================================================== */
  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey || e.altKey || e.metaKey) return;
    if (!/^[1-9]$/.test(e.key)) return;
    var a = document.activeElement;
    if (a && a.matches && a.matches('input,select,textarea')) return;
    var t = document.querySelector('[data-menu-key="' + e.key + '"]');
    if (!t) return;
    e.preventDefault();
    fb.ok();
    if (t.tagName === 'A') { location.href = t.getAttribute('href'); }
    else { t.click(); }
  });

  /* ===================================================================
     VÝBEROVÝ GRID
     Jedno ťuknutie riadok označí, dvojité ho potvrdí. Dotykové zariadenia
     posielajú dblclick nespoľahlivo, preto sa druhé ťuknutie do 400 ms
     na ten istý riadok vyhodnocuje ručne.
     =================================================================== */
  var confirmBtn = document.querySelector('[data-grid-confirm]');
  var lastRow = null;
  var lastAt = 0;

  function selectRow(tr) {
    var tbody = tr.parentNode;
    var rows = tbody.querySelectorAll('tr');
    for (var i = 0; i < rows.length; i++) rows[i].classList.remove('sel');
    tr.classList.add('sel');
    if (confirmBtn) confirmBtn.setAttribute('href', tr.getAttribute('data-url') || '#');

    /* Označenie riadku musí prepnúť aj ostatné tlačidlá pod tabuľkou –
       Presun, Oprava, Vykryť, Zrušiť – inak by pracovali s riadkom,
       ktorý bol označený pri načítaní stránky. */
    var id = tr.getAttribute('data-sel');
    if (id === null) return;

    var links = document.querySelectorAll('[data-sel-url]');
    for (var j = 0; j < links.length; j++) {
      var tpl = links[j].getAttribute('data-sel-url') || '';
      links[j].setAttribute('href', tpl.replace(/__SEL__/g, encodeURIComponent(id)));
      links[j].classList.toggle('off', id === '');
    }
    var fields = document.querySelectorAll('[data-sel-input]');
    for (var k = 0; k < fields.length; k++) {
      fields[k].value = id;
      var btn = fields[k].form ? fields[k].form.querySelector('button') : null;
      if (btn) { btn.disabled = (id === ''); btn.classList.toggle('off', id === ''); }
    }
  }

  /* Delegovanie na dokumente: obsluha platí pre všetky riadky každej tabuľky,
     nielen pre tie, ktoré existovali pri načítaní stránky. */
  document.addEventListener('click', function (e) {
    var tr = e.target.closest ? e.target.closest('table[data-grid] tbody tr[data-url]') : null;
    if (!tr) return;
    e.preventDefault();
    var url = tr.getAttribute('data-url');
    var now = Date.now();
    if (tr === lastRow && now - lastAt < 400) {      // druhé ťuknutie = potvrdenie
      lastRow = null;
      fb.ok();
      location.href = url;
      return;
    }
    lastRow = tr;
    lastAt = now;
    selectRow(tr);
    fb.tap();
  });

  document.addEventListener('dblclick', function (e) {
    var tr = e.target.closest ? e.target.closest('table[data-grid] tbody tr[data-url]') : null;
    if (!tr) return;
    e.preventDefault();
    location.href = tr.getAttribute('data-url');
  });

  /* ============ INŠTALÁCIA NA PLOCHU (PWA) ============
     Terminál sa dá pridať na plochu a spúšťať ako aplikácia – bez
     panela prehliadača zostane na displeji viac miesta na zoznamy. */
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('sw.js').catch(function () {
        /* bez servisného pracovníka terminál funguje ďalej, len sa
           nedá nainštalovať a vzhľad sa načítava zo siete */
      });
    });
  }

  var installEvt = null;
  var installBtn = document.getElementById('scInstall');
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    installEvt = e;
    if (installBtn) installBtn.hidden = false;
  });
  if (installBtn) {
    installBtn.addEventListener('click', function () {
      if (!installEvt) return;
      installEvt.prompt();
      installEvt.userChoice.then(function () {
        installEvt = null;
        installBtn.hidden = true;
      });
    });
  }
  window.addEventListener('appinstalled', function () {
    if (installBtn) installBtn.hidden = true;
  });

  /* ================= OCHRANA PROTI DVOJITÉMU ODOSLANIU ================= */
  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function () {
      setTimeout(function () {
        f.querySelectorAll('button[type=submit],button:not([type])').forEach(function (b) { b.disabled = true; });
      }, 10);
    });
  });

  /* ====================== POTVRDENIE AKCIÍ ====================== */
  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-confirm]');
    if (!el || el.getAttribute('data-ok') === '1') { return; }
    e.preventDefault();
    e.stopPropagation();
    askBig(el.getAttribute('data-confirm'), function () {
      /* po potvrdení pustíme pôvodnú akciu ďalej */
      el.setAttribute('data-ok', '1');
      if (el.tagName === 'A') { location.href = el.getAttribute('href'); }
      else { el.click(); }
    });
  }, true);

  /* Otázka cez celú obrazovku – malé systémové okienko sa na čítačke
     v rukaviciach trafí ťažko a ľahko sa prehliadne. */
  function askBig(msg, onYes) {
    var d = document.createElement('div');
    d.className = 'sc-dlg ask';
    d.setAttribute('role', 'alertdialog');
    d.innerHTML =
      '<div class="box"><div class="hd"><span>Potvrdenie</span></div>' +
      '<div class="msg"><p></p></div><div class="btns">' +
      '<button type="button" class="sc-btn green" data-yes>&#10003; Áno</button>' +
      '<button type="button" class="sc-btn red" data-no>&#10007; Nie</button>' +
      '</div></div>';
    d.querySelector('p').textContent = msg || 'Pokračovať?';
    document.body.appendChild(d);
    var close = function () { if (d.parentNode) { d.parentNode.removeChild(d); } };
    d.querySelector('[data-yes]').addEventListener('click', function () { close(); fb.ok(); onYes(); });
    d.querySelector('[data-no]').addEventListener('click', function () { close(); fb.tap(); });
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
    setTimeout(function () { d.querySelector('[data-yes]').focus(); }, 30);
  }

  /* chybový dialóg vykreslený serverom sa zatvára tlačidlom OK */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-dlg-close]');
    if (!b) { return; }
    var d = b.closest('.sc-dlg');
    if (d && d.parentNode) { d.parentNode.removeChild(d); }
  });

  /* ====================== MNOŽSTVO ====================== */
  var qty = document.querySelector('[data-qty]');
  if (qty) {
    var step = parseFloat(qty.getAttribute('data-step') || '1') || 1;
    var round = function (v) { return Math.round(v * 1000) / 1000; };
    var setQ = function (v) { qty.value = v > 0 ? round(v) : 0; };

    document.querySelectorAll('[data-qty-plus]').forEach(function (b) {
      b.addEventListener('click', function () { setQ((parseFloat(qty.value) || 0) + step); fb.tap(); });
    });
    document.querySelectorAll('[data-qty-minus]').forEach(function (b) {
      b.addEventListener('click', function () { setQ((parseFloat(qty.value) || 0) - step); fb.tap(); });
    });
    document.querySelectorAll('[data-qty-pack]').forEach(function (b) {
      b.addEventListener('click', function () {
        var pack = parseFloat(b.getAttribute('data-qty-pack')) || 0;
        if (pack > 0) { setQ((parseFloat(qty.value) || 0) + pack); fb.tap(); }
      });
    });
    document.querySelectorAll('[data-qty-set]').forEach(function (b) {
      b.addEventListener('click', function () { qty.value = b.getAttribute('data-qty-set'); fb.tap(); });
    });
  }

  /* ====================== KAMERA – html5-qrcode ====================== */
  var camBtn  = document.getElementById('scCamBtn');
  var camWrap = document.getElementById('scCam');
  if (!camBtn || !camWrap || !input) return;

  /* Knižnica je uložená na vlastnom serveri – žiadne sťahovanie od tretích strán. */
  var CDN = '../assets/vendor/html5-qrcode/html5-qrcode.min.js';
  var scanner = null;
  var cameras = [];
  var camIdx = 0;
  var torchOn = false;
  var busy = false;

  var elClose  = document.getElementById('scCamX');
  var elTorch  = document.getElementById('scTorch');
  var elSwitch = document.getElementById('scSwitch');
  var elMsg    = document.getElementById('scCamMsg');

  function msg(t) { if (elMsg) elMsg.textContent = t || ''; }

  function loadLib() {
    return new Promise(function (resolve, reject) {
      if (window.Html5Qrcode) { resolve(); return; }
      var s = document.createElement('script');
      s.src = CDN;
      s.onload = function () { window.Html5Qrcode ? resolve() : reject(new Error('lib')); };
      s.onerror = function () { reject(new Error('net')); };
      document.head.appendChild(s);
    });
  }

  /* formáty typické pre sklad – užší výber = rýchlejšie a spoľahlivejšie čítanie */
  function formats() {
    if (!window.Html5QrcodeSupportedFormats) return undefined;
    var F = window.Html5QrcodeSupportedFormats;
    return [F.EAN_13, F.EAN_8, F.CODE_128, F.CODE_39, F.UPC_A, F.UPC_E, F.ITF, F.QR_CODE];
  }

  function onHit(text) {
    if (busy) return;
    busy = true;
    fb.ok();
    msg('Načítané: ' + text);
    stop().then(function () { submitCode(text); });
  }

  function start() {
    camWrap.hidden = false;
    msg('Spúšťam kameru…');
    return loadLib().then(function () {
      scanner = new window.Html5Qrcode('scCamView', { verbose: false });
      return window.Html5Qrcode.getCameras().then(function (list) {
        cameras = list || [];
        // uprednostni zadnú kameru
        var back = cameras.findIndex(function (c) { return /back|rear|environment|zadn/i.test(c.label || ''); });
        camIdx = back >= 0 ? back : (cameras.length ? cameras.length - 1 : 0);
        if (elSwitch) elSwitch.style.display = cameras.length > 1 ? '' : 'none';
        return startWith(cameras.length ? cameras[camIdx].id : { facingMode: 'environment' });
      }).catch(function () {
        return startWith({ facingMode: 'environment' });
      });
    }).catch(function (e) {
      camWrap.hidden = true;
      alert(e && e.message === 'net'
        ? 'Knižnicu skenera sa nepodarilo načítať – terminál je bez pripojenia na internet.\n\nPoužite pripojenú čítačku alebo zadajte kód ručne.'
        : 'Skener kamery sa nepodarilo spustiť.');
    });
  }

  function startWith(camera) {
    var cfg = {
      fps: 12,
      qrbox: function (w, h) {
        var side = Math.floor(Math.min(w, h) * 0.82);
        return { width: side, height: Math.floor(side * 0.55) };
      },
      aspectRatio: 1.7,
      formatsToSupport: formats(),
      experimentalFeatures: { useBarCodeDetectorIfSupported: true }
    };
    return scanner.start(camera, cfg, onHit, function () { /* neúspešné snímky ignorujeme */ })
      .then(function () {
        busy = false;
        msg('Namierte na čiarový kód');
        updateTorchButton();
      })
      .catch(function (err) {
        camWrap.hidden = true;
        alert('Kameru sa nepodarilo spustiť.\n' + (err && err.message ? err.message : '') +
              '\n\nNa telefóne je kamera dostupná len cez HTTPS.');
      });
  }

  function stop() {
    if (!scanner) { camWrap.hidden = true; return Promise.resolve(); }
    return scanner.stop().then(function () {
      try { scanner.clear(); } catch (e) {}
      scanner = null; torchOn = false;
      camWrap.hidden = true;
    }).catch(function () {
      scanner = null;
      camWrap.hidden = true;
    });
  }

  function updateTorchButton() {
    if (!elTorch) return;
    var ok = false;
    try {
      var caps = scanner.getRunningTrackCapabilities();
      ok = !!(caps && caps.torch);
    } catch (e) { ok = false; }
    elTorch.style.display = ok ? '' : 'none';
  }

  if (elClose) elClose.addEventListener('click', function () { stop(); });

  if (elTorch) {
    elTorch.addEventListener('click', function () {
      if (!scanner) return;
      torchOn = !torchOn;
      scanner.applyVideoConstraints({ advanced: [{ torch: torchOn }] })
        .then(function () { elTorch.classList.toggle('on', torchOn); })
        .catch(function () { elTorch.style.display = 'none'; });
    });
  }

  if (elSwitch) {
    elSwitch.addEventListener('click', function () {
      if (!scanner || cameras.length < 2) return;
      camIdx = (camIdx + 1) % cameras.length;
      var id = cameras[camIdx].id;
      scanner.stop().then(function () { startWith(id); });
    });
  }

  camBtn.addEventListener('click', function () {
    if (!camWrap.hidden) { stop(); return; }
    start();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !camWrap.hidden) stop();
  });

  // pri odchode zo stránky uvoľni kameru
  window.addEventListener('pagehide', function () { if (scanner) { try { scanner.stop(); } catch (e) {} } });
})();
