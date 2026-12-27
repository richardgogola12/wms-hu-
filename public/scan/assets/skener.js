/* =====================================================================
   WMS Skener – webová verzia.

   Rovnaké obrazovky, postupy a kontroly ako aplikácia pre Android:
   príjem, výdaj, zmena umiestnenia, kontrola, inventúra (regál → tovar
   aj tovar → počet → regál), oprava spočítaného, zadanie bez skenovania,
   kamera v bubline (posun, veľkosť, svetlo, priehľadnosť, zbalenie).
   Hovorí s tým istým rozhraním (api.php) – každý zápis kontroluje server.
   ===================================================================== */
(function () {
  'use strict';

  var VERSION = '1.14';
  var API = 'api.php';

  /* ------------------------------------------------------------------
     NASTAVENIA (v prehliadači)
     ------------------------------------------------------------------ */
  var P = (function () {
    var KEY = 'wmsSkener';
    var d = {};
    try {
      /* prevzatie nastavení zo staršej verzie (kľúč rgaSkener) */
      if (!localStorage.getItem(KEY) && localStorage.getItem('rgaSkener')) {
        localStorage.setItem(KEY, localStorage.getItem('rgaSkener'));
        localStorage.removeItem('rgaSkener');
      }
      d = JSON.parse(localStorage.getItem(KEY) || '{}') || {};
    } catch (e) { d = {}; }
    function save() { try { localStorage.setItem(KEY, JSON.stringify(d)); } catch (e) { /* plné úložisko */ } }
    return {
      get: function (k, def) { return Object.prototype.hasOwnProperty.call(d, k) ? d[k] : def; },
      set: function (k, v) { d[k] = v; save(); },
      del: function (k) { delete d[k]; save(); }
    };
  })();
  /* názov a logo inštalácie – posiela ich server (nastavuje správca) */
  function brandName() { return P.get('brandName', '') || 'WMS'; }
  function brandFrom(r) {
    if (r && r.brand && r.brand.name) {
      P.set('brandName', r.brand.name);
      P.set('brandLogo', r.brand.logo || '');
      document.title = r.brand.name + ' Skener';
    }
  }

  /* ------------------------------------------------------------------
     POMÔCKY
     ------------------------------------------------------------------ */
  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text !== undefined && text !== null) { e.textContent = text; }
    return e;
  }
  function add(parent) {
    for (var i = 1; i < arguments.length; i++) {
      if (arguments[i]) { parent.appendChild(arguments[i]); }
    }
    return parent;
  }
  function qty(v) {
    v = Number(v) || 0;
    if (Math.abs(v - Math.round(v)) < 0.0005) { return String(Math.round(v)); }
    return v.toFixed(3).replace(/0+$/, '').replace('.', ',');
  }
  function parseNum(s) {
    s = String(s || '').trim().replace(',', '.').replace(/\s/g, '');
    if (s === '' || isNaN(Number(s))) { return -1; }
    return Number(s);
  }
  function scanToken() {
    var a = new Uint8Array(8);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  function toast(s) {
    var t = el('div', 'sk-toast', s);
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 2600);
  }

  /* ------------------------------------------------------------------
     DENNÍK UDALOSTÍ – posledných 150 záznamov pre hlásenie problému
     ------------------------------------------------------------------ */
  var LOG = (function () {
    var a = [];
    try { a = JSON.parse(localStorage.getItem('wmsSkenerLog') || '[]') || []; } catch (e) { a = []; }
    var t = null;
    return {
      add: function (s) {
        var d = new Date();
        var ts = ('0' + d.getDate()).slice(-2) + '.' + ('0' + (d.getMonth() + 1)).slice(-2) + ' '
          + d.toTimeString().slice(0, 8);
        a.push(ts + '  ' + String(s).slice(0, 300));
        if (a.length > 150) { a = a.slice(-150); }
        clearTimeout(t);
        t = setTimeout(function () { try { localStorage.setItem('wmsSkenerLog', JSON.stringify(a)); } catch (e) { /* plné */ } }, 300);
      },
      text: function () { return a.join('\n'); },
      count: function () { return a.length; }
    };
  })();
  window.addEventListener('error', function (e) { LOG.add('CHYBA JS ' + (e.message || '') + ' @' + (e.lineno || '')); });

  /* ------------------------------------------------------------------
     ZVUK A VIBRÁCIE
     ------------------------------------------------------------------ */
  var audio = null;
  function beep(type) {
    var trig = type === 'trigger';
    if (trig && !P.get('trigClick', true)) { return; }
    var vol = Math.max(10, Math.min(100, P.get('sndVol', 90))) / 100;
    if (P.get('sndOn', true)) try {
      if (!audio) { audio = new (window.AudioContext || window.webkitAudioContext)(); }
      if (audio.state === 'suspended') { audio.resume(); }
      var seq = type === 'err' ? [[330, 0.16], [0, 0.06], [260, 0.24]]
        : type === 'warn' ? [[880, 0.07], [0, 0.05], [880, 0.07]] : trig ? [[2200, 0.03]] : [[1400, 0.09]];
      var t = audio.currentTime;
      seq.forEach(function (s) {
        if (s[0] > 0) {
          var o = audio.createOscillator(), g = audio.createGain();
          o.type = type === 'err' ? 'square' : 'sine';
          o.frequency.value = s[0];
          g.gain.setValueAtTime(0.3 * vol, t);
          g.gain.exponentialRampToValueAtTime(0.001, t + s[1]);
          o.connect(g); g.connect(audio.destination);
          o.start(t); o.stop(t + s[1]);
        }
        t += s[1];
      });
    } catch (e) { /* bez zvuku */ }
    if (navigator.vibrate && P.get('vibOn', true)) {
      navigator.vibrate(type === 'err' ? [90, 70, 180] : type === 'warn' ? [50, 50, 50] : trig ? [15] : [40]);
    }
  }

  /* ------------------------------------------------------------------
     SERVER
     ------------------------------------------------------------------ */
  function request(action, method, data) {
    var url = API + '?a=' + encodeURIComponent(action);
    var opt = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    var tok = P.get('token', '');
    opt.headers['X-Beat'] = '5';          // posielame znamenie každých 5 s – server nemusí čakať dlhšie
    if (action === 'leave' || action === 'hide') { opt.keepalive = true; }
    if (tok) { opt.headers.Authorization = 'Bearer ' + tok; opt.headers['X-Auth-Token'] = tok; }
    if (P.get('cid', 0)) { opt.headers['X-Company'] = String(P.get('cid', 0)); }
    if (P.get('wid', 0)) { opt.headers['X-Warehouse'] = String(P.get('wid', 0)); }
    if (method === 'GET') {
      Object.keys(data || {}).forEach(function (k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(data[k]);
      });
    } else {
      opt.headers['Content-Type'] = 'application/json; charset=utf-8';
      opt.body = JSON.stringify(data || {});
    }
    var t0 = Date.now();
    var safe = (action === 'login' || action === 'pin_set') ? '' : JSON.stringify(data || {}).replace(/"password":"[^"]*"/, '').slice(0, 120);
    return fetch(url, opt).then(function (r) {
      return r.text().then(function (t) {
        var j;
        try { j = JSON.parse(t); } catch (e) {
          j = { ok: false, code: 'server', error: 'Server odpovedal neočakávane (' + r.status + ').' };
        }
        if (!(j.ok && action === 'ping')) { LOG.add(action + ' ' + safe + ' → ' + (j.ok ? 'OK' : (j.code || 'chyba') + ': ' + (j.error || '')) + ' (' + (Date.now() - t0) + ' ms)'); }
        return j;
      });
    }).catch(function () {
      LOG.add(action + ' ' + safe + ' → BEZ SPOJENIA (' + (Date.now() - t0) + ' ms)');
      return { ok: false, code: 'net', error: 'Bez spojenia so serverom. Skontrolujte sieť a skúste znova.' };
    });
  }

  /* ------------------------------------------------------------------
     KOSTRA OBRAZOVKY
     ------------------------------------------------------------------ */
  var app = document.getElementById('app');
  var cur = null;          // aktuálna obrazovka
  var stack = [];          // obrazovky pod ňou
  var running = 0;
  var dlgOpen = 0;
  var pinAsked = false;

  function Screen(opts) {
    var s = this;
    s.opts = opts || {};
    s.root = el('div');
    s.root.style.cssText = 'display:flex;flex-direction:column;height:100%';
    var head = el('div', 'sk-head');
    if (s.opts.back !== false) {
      var b = el('button', 'sk-back', '←');
      b.setAttribute('aria-label', 'Späť');
      b.onclick = function () { goBack(); };
      head.appendChild(b);
    } else {
      head.appendChild(el('div', 'sk-sp'));
    }
    var tb = el('div', 'sk-tbox');
    s.titleEl = el('div', 'sk-title');
    s.subEl = el('div', 'sk-sub');
    add(tb, s.titleEl, s.subEl);
    head.appendChild(tb);
    s.busyEl = el('div', 'sk-busy');
    s.body = el('div', 'sk-body');
    s.msgEl = el('div', 'sk-msg');
    s.msgEl.onclick = function () { s.msgEl.className = 'sk-msg'; };
    s.bottom = el('div', 'sk-bottom');
    add(s.root, head, s.busyEl, s.body, s.msgEl, s.bottom);
    s.scan = null;
    s.lastCode = '';
    s.lastAt = 0;
  }
  /* server prihlásenie ukončil (odhlásil správca, zmena hesla, obsadená licencia) */
  function loggedOut(msg) {
    P.set('token', '');
    stack = [];
    while (dlgOpen) { var n = dlgOpen; closeTopDialog(); if (dlgOpen >= n) { break; } }
    setScreen(new LoginScreen(msg || 'Prihláste sa znova.'), true);
  }
  Screen.prototype = {
    setTitles: function (t, sub) { this.titleEl.textContent = t; this.subEl.textContent = sub || ''; },
    /* hlásenie dole */
    show: function (s, bg, fg) {
      this.msgEl.textContent = s;
      this.msgEl.style.background = bg;
      this.msgEl.style.color = fg;
      this.msgEl.className = 'sk-msg on';
    },
    msgOk: function (s) { this.show(s, 'var(--ok-bg)', 'var(--ok)'); beep('ok'); },
    msgErr: function (s) { LOG.add('[' + (this.name || '') + '] chyba: ' + s); this.show(s, 'var(--bad-bg)', 'var(--bad)'); beep('err'); },
    msgWarn: function (s) { LOG.add('[' + (this.name || '') + '] upozornenie: ' + s); this.show(s, 'var(--warn-bg)', 'var(--mark-ink)'); beep('warn'); },
    msgInfo: function (s) { this.show(s, '#fff', 'var(--ink)'); },
    msgClear: function () { this.msgEl.className = 'sk-msg'; },
    failed: function (r) {
      if (r && r.ok) { return false; }
      this.msgErr((r && r.error) || 'Nastala chyba.');
      if (r && r.code === 'notfound' && (r.new_product || r.new_location)) { createOffer(this, r); }
      return true;
    },
    section: function (s) { return el('div', 'sk-section', s); },
    empty: function (s) { return el('div', 'sk-empty', s); },
    /* server s ukazovateľom priebehu a spoločným spracovaním chýb */
    call: function (action, method, data, ok) {
      var s = this;
      running++;
      s.busyEl.className = 'sk-busy on';
      return request(action, method, data).then(function (r) {
        running = Math.max(0, running - 1);
        if (running === 0) { s.busyEl.className = 'sk-busy'; }
        if (s !== cur) { return; }
        if (!r.ok && r.code === 'auth' && action !== 'login') { loggedOut(r.error); return; }
        /* predvolený PIN 1111 – server nič iné nedovolí, kým sa nezmení */
        if (!r.ok && r.code === 'pin_change') {
          if (!pinAsked) {
            pinAsked = true;
            pinChange(s, '1111', true, function () { pinAsked = false; setScreen(new MenuScreen(), true); });
          }
          return;
        }
        /* licencia, zariadenie, sklad, právo – vždy s presným nadpisom zo servera */
        if (!r.ok && (r.code === 'device' || r.code === 'license' || r.code === 'warehouse' || r.code === 'right')) {
          beep('err');
          var btns = [['Zavrieť', null]];
          if (r.code === 'device' || r.code === 'warehouse') {
            btns.push(['Zmeniť sklad', function () { push(new WarehouseScreen()); }]);
          }
          dialog({ title: r.title || (r.code === 'license' ? 'Licencia' : r.code === 'right' ? 'Nemáte povolenie' : 'Skener nemá prístup'),
            message: r.error, buttons: btns });
          s.msgErr(r.error);
          return;
        }
        ok(r);
      });
    },
    get: function (a, q, ok) { return this.call(a, 'GET', q, ok); },
    post: function (a, b, ok) { return this.call(a, 'POST', b, ok); },

    /* veľké pole na kód: čítačka (klávesnica) + ručné zadanie + kamera */
    addScanField: function (parent, hint) {
      var s = this;
      var row = el('div', 'sk-scanrow');
      var f = el('input', 'sk-field');
      f.type = 'text';
      f.placeholder = hint;
      f.autocomplete = 'off';
      f.autocapitalize = 'off';
      f.spellcheck = false;
      f.setAttribute('autocorrect', 'off');
      f.setAttribute('inputmode', 'none');      // čítačka píše sama; klávesnica len na ťuknutie
      f.addEventListener('pointerdown', function () { f.setAttribute('inputmode', 'text'); });
      f.addEventListener('blur', function () { f.setAttribute('inputmode', 'none'); });
      f.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.keyCode === 13) {
          e.preventDefault();
          var code = f.value.trim();
          f.value = '';
          if (code) { s.deliver(code); }
        }
      });
      row.appendChild(f);
      if (P.get('manual', true)) {
        var m = el('button', 'sk-sq', '⌨');
        m.setAttribute('aria-label', 'Zadať ručne');
        m.onclick = function () { manualDialog(s, s.expectKind()); };
        row.appendChild(m);
      }
      var cam = el('button', 'sk-sq dark');
      cam.setAttribute('aria-label', 'Kamera');
      cam.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M9 3 7.2 5H4a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3.2L15 3H9zm3 5a5 5 0 1 1 0 10 5 5 0 0 1 0-10zm0 2a3 3 0 1 0 0 6 3 3 0 0 0 0-6z"/></svg>';
      cam.onclick = function () { P.set('bOn', true); Bubble.open(true); };
      row.appendChild(cam);
      parent.appendChild(row);
      s.scan = f;
      return f;
    },
    focusScan: function () {
      if (this.scan && !dlgOpen && document.body.contains(this.scan)) {
        try { this.scan.focus({ preventScroll: true }); } catch (e) { this.scan.focus(); }
      }
    },
    deliver: function (code) {
      var now = Date.now();
      if (code === this.lastCode && now - this.lastAt < 400) { return; }   // dvojitý sken z čítačky
      this.lastCode = code;
      this.lastAt = now;
      LOG.add('[' + (this.name || '') + '] sken ' + code);
      if (running > 0) {
        this.msgWarn('Počkajte, predchádzajúci sken sa ešte spracúva.');
        return;
      }
      this.onScan(code);
    },
    deliverManual: function (code) {
      request('lookup_used', 'POST', { code: code, where: this.name || '' });
      this.lastCode = '';
      this.deliver(code);
    },
    hasScan: function () { return !!this.scan; },
    onScan: function () { /* obrazovka bez skenovania */ },
    expectKind: function () { return 'any'; },
    lookupScope: function () { /* bez obmedzenia */ },
    onResume: function () { },
    onLeave: function () { },
    btn: function (text, cls, fn) {
      var b = el('button', 'sk-btn' + (cls ? ' ' + cls : ''), text);
      b.onclick = fn;
      return b;
    },
    pair: function (a, b) { return add(el('div', 'sk-pair'), a, b); },
    card: function (cls, fn) {
      var c = el('button', 'sk-card' + (cls ? ' ' + cls : ''));
      c.type = 'button';
      if (fn) { c.onclick = fn; }
      return c;
    },
    row: function (left, right, rightCls) {
      var r = el('div', 'sk-row');
      var l = el('div', 'l');
      left.forEach(function (x) { if (x) { l.appendChild(x); } });
      r.appendChild(l);
      if (right !== null && right !== undefined) { r.appendChild(el('div', 'r ' + (rightCls || 't20'), right)); }
      return r;
    }
  };
  function inherit(Ctor) {
    Ctor.prototype = Object.create(Screen.prototype);
    Ctor.prototype.constructor = Ctor;
  }

  /* ------------------------------------------------------------------
     NAVIGÁCIA (aj tlačidlo Späť v prehliadači / telefóne)
     ------------------------------------------------------------------ */
  function setScreen(s, replace) {
    LOG.add('obrazovka ' + (s.name || '?'));
    if (cur) { cur.onLeave(); }
    cur = s;
    app.innerHTML = '';
    app.appendChild(s.root);
    Bubble.attach(s.hasScan());
    s.onResume();
    setTimeout(function () { s.focusScan(); }, 150);
    if (!replace) { try { history.pushState({ sk: stack.length }, ''); } catch (e) { /* bez histórie */ } }
  }
  function push(s) {
    if (cur) { stack.push(cur); cur.onLeave(); }
    cur = null;
    setScreen(s, false);
  }
  var popping = false;
  function goBack() {
    if (dlgOpen) { return; }
    if (cur && cur.onBack && cur.onBack() === false) { return; }
    if (!stack.length) {
      confirmDlg('Zavrieť skener?', 'Zavrieť', function () { window.location.href = '../index.php'; });
      return;
    }
    popping = true;
    try { history.back(); } catch (e) { popping = false; }
    var prev = stack.pop();
    cur.onLeave();
    cur = null;
    setScreen(prev, true);
  }
  window.addEventListener('popstate', function () {
    if (popping) { popping = false; return; }
    if (dlgOpen) { closeTopDialog(); try { history.pushState({}, ''); } catch (e) { /* nič */ } return; }
    if (stack.length) {
      var prev = stack.pop();
      if (cur && cur.onBack) { cur.onBack(); }
      if (cur) { cur.onLeave(); }
      cur = null;
      setScreen(prev, true);
    } else {
      try { history.pushState({ sk: 'root' }, ''); } catch (e) { /* nič */ }
      confirmDlg('Zavrieť skener?', 'Zavrieť', function () { window.location.href = '../index.php'; });
    }
  });
  function finish() { goBack(); }

  /* ------------------------------------------------------------------
     DIALÓGY
     ------------------------------------------------------------------ */
  var dialogs = [];
  /** Karta s údajmi: riadok „Názov: hodnota" ako dvojica, prvý riadok ako názov tovaru. */
  function infoCard(lines) {
    var card = el('div', 'sk-info');
    var first = true;
    String(lines || '').split('\n').forEach(function (l) {
      l = l.trim();
      if (!l) { return; }
      var k = l.indexOf(': ');
      if (k > 0 && k < 28) {
        var r = el('div', 'kv');
        add(r, el('span', '', l.slice(0, k)), el('span', '', l.slice(k + 2)));
        card.appendChild(r);
      } else {
        card.appendChild(el('div', first ? 'nm' : 'tx', l));
      }
      first = false;
    });
    return card;
  }
  /**
   * Okno – panel zdola. o.title, o.sub, o.info (karta s údajmi), o.message,
   * o.content, o.actions [[ikona, názov, popis, 'ok'|'bad'|'', fn]],
   * o.buttons [[text, fn, 'keep'?]] – posledné je hlavné (plné), červené pri mazaní.
   */
  /* ---------------- NEZNÁMY KÓD: založiť kartu alebo regál ---------------- */
  function createOffer(s, r) {
    var acts = [];
    if (r.new_location) {
      acts.push(['▦', 'Založiť regál', 'nová lokácia na tomto sklade', '', function () { newLocDialog(s, r.scanned); }]);
    }
    if (r.new_product) {
      acts.push(['＋', 'Založiť skladovú kartu', 'nový tovar – kód, názov, jednotka', '', function () { newProdDialog(s, r); }]);
    }
    dialog({ title: 'Kód ' + r.scanned + ' nepoznám', sub: 'Čo je to za kód?', actions: acts, buttons: [['Zrušiť', null]], single: 'sec' });
  }
  function dlgField(box, label, value, ph) {
    box.appendChild(el('div', 't15 b mut', label));
    var f = el('input', 'sk-field');
    f.type = 'text';
    f.value = value || '';
    f.placeholder = ph || '';
    f.autocomplete = 'off';
    f.style.cssText = 'margin:4px 0 12px;font-size:19px';
    box.appendChild(f);
    return f;
  }
  function rescan(s, code) {
    s.lastCode = '';
    setTimeout(function () { if (cur === s) { s.onScan(code); } }, 150);
  }
  function newProdDialog(s, r) {
    var box = el('div');
    var fc = dlgField(box, 'Kód tovaru', r.scanned);
    var fn = dlgField(box, 'Názov', '', 'napr. Kliešte kombinované 180 mm');
    box.appendChild(el('div', 't15 b mut', 'Merná jednotka'));
    var chips = el('div', 'sk-chipsrow');
    chips.style.flexWrap = 'wrap';
    var unit = (r.units && r.units.length) ? r.units[0].id : 0;
    (r.units || []).forEach(function (u) {
      var c = el('button', 'sk-chip' + (u.id === unit ? ' strong' : ''), u.code);
      c.title = u.name;
      c.onclick = function () {
        unit = u.id;
        Array.prototype.forEach.call(chips.childNodes, function (x) { x.className = 'sk-chip'; });
        c.className = 'sk-chip strong';
      };
      chips.appendChild(c);
    });
    box.appendChild(chips);
    var cat = 0;
    if (r.categories && r.categories.length) {
      box.appendChild(el('div', 't15 b mut', 'Kategória'));
      var cb = el('button', 'sk-field');
      cb.type = 'button';
      cb.style.cssText = 'margin:4px 0 12px;font-size:19px;text-align:left;width:100%;background:#fff';
      cb.textContent = 'Bez kategórie ›';
      cb.onclick = function () {
        var f = el('input', 'sk-field');
        f.placeholder = 'Hľadať kategóriu…';
        f.style.cssText = 'margin-bottom:8px;font-size:18px';
        var list = el('div', 'sk-list');
        list.style.cssText = 'max-height:46vh;overflow:auto';
        var box2 = add(el('div'), f, list);
        var d2 = dialog({ title: 'Kategória', content: box2, buttons: [['Zrušiť', null]], single: 'sec' });
        function pick(id, name) { cat = id; cb.textContent = name + ' ›'; d2.close(); }
        function paint() {
          var q = f.value.trim().toLowerCase();
          list.innerHTML = '';
          if (!q) { var n = el('button', '', 'Bez kategórie'); n.onclick = function () { pick(0, 'Bez kategórie'); }; list.appendChild(n); }
          r.categories.forEach(function (c) {
            if (q && c.name.toLowerCase().indexOf(q) < 0) { return; }
            var b = el('button', c.id === cat ? 'on' : '', c.name);
            b.onclick = function () { pick(c.id, c.name); };
            list.appendChild(b);
          });
        }
        f.oninput = paint;
        paint();
        if (r.categories.length > 8) { setTimeout(function () { f.focus(); }, 60); } else { f.style.display = 'none'; }
      };
      box.appendChild(cb);
    }
    box.appendChild(el('div', 'sk-dlg-info', 'Naskenovaný kód ' + r.scanned + ' sa uloží na kartu, aby sa dal znova načítať. Cenu, DPH a ďalšie údaje doplní kancelária.'));
    dialog({ title: 'Nová skladová karta', content: box, buttons: [['Zrušiť', null], ['Založiť kartu', function (d) {
      var code = fc.value.trim(), name = fn.value.trim();
      if (!code) { fc.focus(); return; }
      if (!name) { fn.focus(); return; }
      s.post('new_product', { code: code, name: name, unit_id: unit, category_id: cat, scanned: r.scanned }, function (x) {
        if (s.failed(x)) { return; }
        d.close();
        s.msgOk(x.message);
        rescan(s, r.scanned);
      });
    }, 'keep']] });
    setTimeout(function () { fn.focus(); }, 60);
  }
  function newLocDialog(s, code0) {
    var box = el('div');
    var fc = dlgField(box, 'Kód regálu', code0);
    var fn = dlgField(box, 'Názov (nepovinné)', '', 'napr. Regál A, 1. polica');
    dialog({ title: 'Nový regál', sub: 'Na sklade, ktorý máte vybraný.', content: box, buttons: [['Zrušiť', null], ['Založiť regál', function (d) {
      var code = fc.value.trim();
      if (!code) { fc.focus(); return; }
      s.post('new_location', { code: code, name: fn.value.trim() }, function (x) {
        if (s.failed(x)) { return; }
        d.close();
        s.msgOk(x.message);
        rescan(s, code);
      });
    }, 'keep']] });
    setTimeout(function () { fn.focus(); }, 60);
  }

  function dialog(o) {
    var ov = el('div', 'sk-ov');
    var d = el('div', 'sk-dlg');
    d.setAttribute('role', 'dialog');
    d.appendChild(el('div', 'sk-dlg-h'));
    if (o.title) { d.appendChild(el('div', 'sk-dlg-t', o.title)); }
    if (o.sub) { d.appendChild(el('div', 'sk-dlg-s', o.sub)); }
    var c = el('div', 'sk-dlg-c');
    if (o.info) { c.appendChild(infoCard(o.info)); }
    if (o.message) { c.appendChild(el('div', 'sk-dlg-m', o.message)); }
    if (o.content) { c.appendChild(o.content); }
    d.appendChild(c);
    var api = { close: close, el: d, buttons: {} };
    (o.actions || []).forEach(function (a) {
      var b = el('button', 'sk-act');
      add(b, el('span', 'ic ' + (a[3] || ''), a[0]),
        add(el('span', 'tx'), el('div', 'lb' + (a[3] === 'bad' ? ' bad' : ''), a[1]), a[2] ? el('div', 'ds', a[2]) : null),
        el('span', 'ar', '›'));
      b.onclick = function () { close(); a[4](); };
      c.appendChild(b);
    });
    if (o.items) {
      var list = el('div', 'sk-list');
      o.items.forEach(function (it, i) {
        var b = el('button', '', it);
        b.onclick = function () { close(); o.onItem(i); };
        list.appendChild(b);
      });
      c.appendChild(list);
    }
    var bs = el('div', 'sk-dlg-b');
    var btns = (o.buttons || []).filter(function (b) { return b !== '|'; });
    btns.forEach(function (b, i) {
      var main = i === btns.length - 1 && btns.length > 0 && (btns.length > 1 || o.single !== 'sec');
      var bad = main && /vynul|zruš|odhlás|vymaž|zavrieť skener/i.test(b[0]) && btns.length > 1;
      var x = el('button', main ? (bad ? 'bad' : 'pri') : '', b[0]);
      x.onclick = function () {
        if (b[2] === 'keep') { b[1](api); return; }
        close();
        if (b[1]) { b[1](); }
      };
      api.buttons[b[0]] = x;
      bs.appendChild(x);
    });
    if (bs.childNodes.length) { d.appendChild(bs); }
    ov.appendChild(d);
    if (o.cancelable !== false) {
      ov.addEventListener('pointerdown', function (e) { if (e.target === ov) { close(); } });
    }
    document.body.appendChild(ov);
    dlgOpen++;
    var closed = false;
    function close() {
      if (closed) { return; }
      closed = true;
      ov.remove();
      dlgOpen = Math.max(0, dlgOpen - 1);
      dialogs.splice(dialogs.indexOf(api), 1);
      if (o.onClose) { o.onClose(); }
      if (!dlgOpen && cur) { setTimeout(function () { cur.focusScan(); }, 100); }
    }
    api.cancelable = o.cancelable !== false;
    dialogs.push(api);
    return api;
  }
  function closeTopDialog() {
    var d = dialogs[dialogs.length - 1];
    if (d && d.cancelable) { d.close(); }
  }
  /**
   * Číselná klávesnica na 4-miestny PIN. Po 4. číslici sa PIN odošle sám
   * (o.onPin(pin, pad)); pad.error(text) ukáže chybu a vymaže číslice.
   * Funguje aj fyzická klávesnica terminálu (číslice, Backspace, Enter).
   */
  function pinPad(o) {
    var box = el('div', 'sk-pin');
    var dots = el('div', 'sk-pin-dots');
    var err = el('div', 'sk-pin-err');
    var val = '';
    function draw() {
      dots.innerHTML = '';
      for (var i = 0; i < 4; i++) { dots.appendChild(el('span', i < val.length ? 'on' : '')); }
    }
    function press(k) {
      if (k === 'del') { val = val.slice(0, -1); draw(); return; }
      if (k === 'ok') { if (val.length === 4) { o.onPin(val, pad); } return; }
      if (val.length >= 4) { return; }
      err.textContent = '';
      val += k;
      draw();
      if (val.length === 4) { var v = val; setTimeout(function () { o.onPin(v, pad); }, 120); }
    }
    var grid = el('div', 'sk-pin-grid');
    ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'del', '0', 'ok'].forEach(function (k) {
      var b = el('button', 'sk-pin-k' + (k === 'del' || k === 'ok' ? ' fn' : ''), k === 'del' ? '⌫' : k === 'ok' ? '✓' : k);
      b.type = 'button';
      b.onclick = function () { press(k); };
      grid.appendChild(b);
    });
    add(box, dots, err, grid);
    draw();
    function onKey(e) {
      var k = /^[0-9]$/.test(e.key) ? e.key : e.key === 'Backspace' ? 'del' : e.key === 'Enter' ? 'ok' : '';
      if (!k) { return; }
      e.preventDefault();
      e.stopImmediatePropagation();      /* nie do čítačky ani do poľa pod oknom */
      press(k);
    }
    document.addEventListener('keydown', onKey, true);
    var d = dialog({ title: o.title, sub: o.sub, content: box, cancelable: o.cancelable !== false,
      buttons: o.cancelable === false ? [] : [['Zrušiť', o.onCancel || null]],
      onClose: function () { document.removeEventListener('keydown', onKey, true); } });
    var pad = {
      close: function () { d.close(); },
      error: function (t) { val = ''; draw(); err.textContent = t || ''; beep('err'); }
    };
    return pad;
  }

  /** Nový PIN dvakrát + uloženie na serveri (old = súčasný PIN). */
  function pinChange(screen, old, forced, done) {
    var sub = forced ? 'Prihlásili ste sa predvoleným PINom – zvoľte si vlastný.' : 'Zadajte nový 4-miestny PIN.';
    function askOld() {
      pinPad({ title: 'Súčasný PIN', sub: 'Zadajte PIN, ktorým sa teraz prihlasujete.', onPin: function (p, pad) { pad.close(); askNew(p); } });
    }
    function askNew(o) {
      pinPad({ title: 'Nový PIN', sub: sub, cancelable: !forced, onPin: function (p1, pad) {
        if (p1 === '1111') { pad.error('PIN 1111 je predvolený – zvoľte iný.'); return; }
        pad.close();
        pinPad({ title: 'Zopakujte nový PIN', sub: 'Pre istotu ešte raz.', cancelable: !forced, onPin: function (p2, pad2) {
          if (p2 !== p1) { pad2.close(); askNew(o); screen.msgWarn('PINy sa nezhodujú – zadajte znova.'); return; }
          screen.post('pin_set', { old: o, 'new': p1 }, function (r) {
            if (!r.ok) {
              pad2.close();
              screen.msgErr(r.error || 'PIN sa nepodarilo zmeniť.');
              if (/nesedí/.test(r.error || '')) { askOld(); } else { askNew(o); }
              return;
            }
            pad2.close();
            screen.msgOk('PIN je zmenený.');
            if (done) { done(); }
          });
        } });
      } });
    }
    if (old) { askNew(old); } else { askOld(); }
  }

  function confirmDlg(text, yes, onYes) {
    dialog({ message: text, buttons: [['Späť', null], [yes, onYes]] });
  }

  /** Zadanie množstva – karta s údajmi, veľké číslo, okrúhle −/+ a rýchle voľby. */
  function qtyDialog(title, info, initial, all, allLabel, ok) {
    var box = el('div');
    var row = el('div', 'sk-qty');
    var minus = el('button', 'pm', '−');
    var plus = el('button', 'pm', '+');
    var f = el('input', 'sk-field num');
    f.type = 'text';
    f.setAttribute('inputmode', 'decimal');
    f.placeholder = '0';
    f.value = initial > 0 ? qty(initial) : '';
    add(row, minus, f, plus);
    box.appendChild(row);
    function step(by) { f.value = qty(Math.max(0, Math.max(0, parseNum(f.value)) + by)); }
    minus.onclick = function () { step(-1); };
    plus.onclick = function () { step(1); };
    var chips = el('div', 'sk-chipsrow');
    function chip(t, strong, fn) {
      var c = el('button', 'sk-chip' + (strong ? ' strong' : ''), t);
      c.onclick = function () { fn(); f.focus(); };
      chips.appendChild(c);
    }
    if (all > 0) { chip((allLabel || 'Všetko') + ' ' + qty(all), true, function () { f.value = qty(all); }); }
    chip('+5', false, function () { step(5); });
    chip('+10', false, function () { step(10); });
    chip('Vymazať', false, function () { f.value = ''; });
    box.appendChild(chips);
    var k = title.indexOf(' – ');
    var head = k > 0 ? title.slice(0, k) : title;
    var sub = k > 0 ? title.slice(k + 3) : '';
    sub = sub ? sub.charAt(0).toUpperCase() + sub.slice(1) : '';
    var d = dialog({ title: head, sub: sub, info: info, content: box,
      buttons: [['Zrušiť', null], ['Potvrdiť', confirmIt, 'keep']] });
    function confirmIt() {
      var q = parseNum(f.value);
      if (q < 0) { f.style.borderColor = 'var(--bad)'; f.focus(); return; }
      d.close();
      ok(q);
    }
    f.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); confirmIt(); } });
    setTimeout(function () { f.focus(); f.select(); }, 60);
  }

  /** Zadanie bez skenovania – hľadá len tam, kde sa pracuje; text sa pamätá pre každú záložku. */
  function manualDialog(screen, expect) {
    var kind = expect || 'any';
    var box = el('div');
    var tabs = el('div', 'sk-tabs');
    var opts = [['product', 'Tovar'], ['location', 'Regál'], ['any', 'Všetko']];
    var tb = opts.map(function (o) {
      var b = el('button', '', o[1]);
      b.onclick = function () {
        if (kind === o[0]) { return; }
        kind = o[0];
        f.value = (P.get('manTxt', {}) || {})[kind] || '';
        paint();
        search();
        f.focus();
      };
      tabs.appendChild(b);
      return b;
    });
    var f = el('input', 'sk-field');
    f.style.marginTop = '10px';
    f.style.height = '62px';
    f.placeholder = 'Kód, názov alebo EAN';
    f.autocomplete = 'off';
    f.spellcheck = false;
    f.setAttribute('enterkeyhint', 'search');
    var hint = el('div', 'sk-hint', 'Napíšte aspoň časť kódu alebo názvu.');
    var list = el('div', 'sk-man-list');
    add(box, tabs, f, hint, list);
    function paint() { tb.forEach(function (b, i) { b.className = opts[i][0] === kind ? 'on' : ''; }); }
    var seq = 0;
    var timer = null;
    function search() {
      var text = f.value.trim();
      var my = ++seq;
      if (!text) { list.innerHTML = ''; hint.textContent = 'Napíšte aspoň časť kódu alebo názvu.'; return; }
      var q = { q: text, kind: kind };
      screen.lookupScope(q);
      request('lookup', 'GET', q).then(function (r) {
        if (my !== seq) { return; }
        list.innerHTML = '';
        if (!r.ok) { hint.textContent = r.error || 'Hľadanie zlyhalo.'; return; }
        var rows = r.rows || [];
        var sc = r.scope || '';
        var where = sc === 'inventúra' ? ' v tejto inventúre' : sc === 'doklad' ? ' na tomto doklade'
          : sc === 'zásoba' ? ' medzi tovarom na sklade' : '';
        hint.textContent = rows.length ? 'Hľadá sa' + (where || ' na sklade') + '. Ťuknite na správnu položku:'
          : 'Nič sa nenašlo' + where + '. Skúste inú časť kódu alebo názvu.';
        rows.forEach(function (o) {
          var c = screen.card(o.kind === 'location' ? 'loc' : '', function () { d.close(); screen.deliverManual(o.code); });
          c.appendChild(el('div', 't18', o.title));
          if (o.sub) { c.appendChild(el('div', 't15 mut', o.sub)); }
          list.appendChild(c);
        });
      });
    }
    f.addEventListener('input', function () {
      var m = P.get('manTxt', {}) || {};
      m[kind] = f.value;
      P.set('manTxt', m);
      clearTimeout(timer);
      timer = setTimeout(search, 300);
    });
    f.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); search(); } });
    var d = dialog({ title: 'Zadať bez skenovania',
      sub: 'Keď štítok nejde naskenovať – nájdite tovar alebo regál podľa kódu či názvu.',
      content: box, buttons: [['Zavrieť', null],
      ['Použiť kód', function () {
        var code = f.value.trim();
        if (!code) { toast('Najprv napíšte kód.'); return; }
        d.close();
        screen.deliverManual(code);
      }, 'keep']] });
    paint();
    f.value = (P.get('manTxt', {}) || {})[kind] || '';
    if (f.value) { search(); }
    setTimeout(function () { f.focus(); f.setSelectionRange(f.value.length, f.value.length); }, 50);
  }

  /* ------------------------------------------------------------------
     KAMERA V BUBLINE
     ------------------------------------------------------------------ */
  var Bubble = (function () {
    var wrap = null, video = null, hit = null, torchBtn = null, permBtn = null, mini = null;
    var stream = null, track = null, detector = null, zx = null, canvas = null, ctx = null;
    var loopOn = false, lastCode = '', lastAt = 0, pauseUntil = 0, enabled = false;
    /* spúšť – rovnaké režimy ako v aplikácii:
       0 bublina stále, číta stále · 1 bublina stále, číta po stlačení spúšte
       2 kamera sa ukáže len na stlačenie spúšte · 3 bublina stále, číta, kým je spúšť držaná */
    var armed = false, shot = false, disarmT = null, downAt = 0, gateEl = null, aimEl = null, downXY = null;
    function mode() { return P.get('camMode', 0); }
    function gated() { return mode() !== 0; }
    function hold() { return mode() === 3; }
    function showState() {
      if (!wrap) { return; }
      var key = !!P.get('trigKey', '');
      gateEl.textContent = hold() ? (key ? 'Držte spúšť' : 'Držte prst na kamere')
        : (key ? 'Stlačte spúšť' : 'Ťuknite sem pre sken');
      gateEl.style.display = gated() && !armed ? 'flex' : 'none';
      aimEl.style.background = gated() && !armed ? 'rgba(232,105,11,.33)' : (armed ? '#FF3B1F' : 'rgba(232,105,11,.8)');
    }
    function arm(ms) {
      armed = true;
      lastCode = '';                 // aj ten istý kód sa po stlačení prečíta znova
      clearTimeout(disarmT);
      disarmT = setTimeout(disarm, ms);
      showState();
    }
    function disarm() {
      clearTimeout(disarmT);
      armed = false;
      if (shot) { endShot(); }
      showState();
    }
    function shotStart() {
      if (!wrap) { build(); document.body.appendChild(wrap); document.body.appendChild(mini); }
      enabled = true;
      place();
      if (!shot) {
        shot = true;
        wrap.style.display = 'block';
        mini.style.display = 'none';
        start();
      }
      arm(10000);
    }
    function endShot() {
      shot = false;
      armed = false;
      stop();
      if (wrap) { wrap.style.display = 'none'; }
    }

    function box() {
      var vw = window.innerWidth, vh = window.innerHeight;
      var w = P.get('bW', Math.round(Math.min(300, vw * 0.62)));
      var h = P.get('bH', Math.round(w * 0.72));
      var x = P.get('bX', vw - w - 12);
      var y = P.get('bY', vh - h - 110);
      return { x: x, y: y, w: w, h: h };
    }
    function clamp(b) {
      var vw = window.innerWidth, vh = window.innerHeight;
      b.w = Math.max(140, Math.min(b.w, vw));
      b.h = Math.max(100, Math.min(b.h, vh));
      b.x = Math.max(0, Math.min(b.x, vw - b.w));
      b.y = Math.max(0, Math.min(b.y, vh - b.h));
      return b;
    }
    function place() {
      var b = clamp(box());
      wrap.style.left = b.x + 'px';
      wrap.style.top = b.y + 'px';
      wrap.style.width = b.w + 'px';
      wrap.style.height = b.h + 'px';
      wrap.style.opacity = String(P.get('bAlpha', 100) / 100);
      var mx = Math.max(0, Math.min(P.get('mX', window.innerWidth - 80), window.innerWidth - 64));
      var my = Math.max(0, Math.min(P.get('mY', window.innerHeight - 170), window.innerHeight - 64));
      mini.style.left = mx + 'px';
      mini.style.top = my + 'px';
    }
    function cb(cls, txt, label) {
      var b = el('button', 'cb ' + cls, txt);
      b.setAttribute('aria-label', label);
      b.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
      return b;
    }
    function build() {
      wrap = el('div', 'sk-bub');
      video = el('video');
      video.setAttribute('playsinline', '');
      video.muted = true;
      hit = el('div', 'hit');
      torchBtn = cb('tl', '☀', 'Svetlo');
      torchBtn.onclick = function () { setTorch(!P.get('torch', false)); };
      var minB = cb('tr', '−', 'Zbaliť');
      minB.onclick = function () { if (mode() === 2) { endShot(); } else { setMin(true); } };
      var alphaB = cb('bl', '◐', 'Priehľadnosť');
      var held = null;
      alphaB.addEventListener('pointerdown', function () {
        held = setTimeout(function () { held = 'long'; P.set('bAlpha', 100); place(); }, 600);
      });
      alphaB.onclick = function () {
        if (held === 'long') { held = null; return; }
        clearTimeout(held);
        var a = P.get('bAlpha', 100) - 15;
        if (a < 30) { a = 100; }
        P.set('bAlpha', a);
        place();
        toast('Priehľadnosť kamery ' + (100 - a) + ' %');
      };
      var rs = cb('br', '⤡', 'Zmeniť veľkosť');
      permBtn = el('button', 'perm', 'Povoliť kameru');
      permBtn.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
      permBtn.onclick = function () { start(); };
      aimEl = el('div', 'aim');
      gateEl = el('div', 'gate');
      add(wrap, video, hit, aimEl, gateEl, torchBtn, minB, alphaB, rs, permBtn);

      /* posun ťahaním, zmena veľkosti dvoma prstami */
      var pts = {}, startB = null, startP = null, startDist = 0;
      wrap.addEventListener('pointerdown', function (e) {
        downXY = { x: e.clientX, y: e.clientY };
        if (hold()) { arm(120000); }          // prst na kamere = držaná spúšť
        pts[e.pointerId] = { x: e.clientX, y: e.clientY };
        wrap.setPointerCapture(e.pointerId);
        startB = box();
        startP = { x: e.clientX, y: e.clientY };
        var k = Object.keys(pts);
        if (k.length === 2) { startDist = dist(pts[k[0]], pts[k[1]]); }
      });
      wrap.addEventListener('pointermove', function (e) {
        if (!pts[e.pointerId] || !startB) { return; }
        pts[e.pointerId] = { x: e.clientX, y: e.clientY };
        var k = Object.keys(pts);
        var b = { x: startB.x, y: startB.y, w: startB.w, h: startB.h };
        if (k.length >= 2 && startDist > 0) {
          var f = dist(pts[k[0]], pts[k[1]]) / startDist;
          b.w = Math.round(startB.w * f);
          b.h = Math.round(startB.h * f);
        } else {
          b.x = startB.x + e.clientX - startP.x;
          b.y = startB.y + e.clientY - startP.y;
        }
        b = clamp(b);
        P.set('bX', b.x); P.set('bY', b.y); P.set('bW', b.w); P.set('bH', b.h);
        place();
      });
      function up(e) {
        if (hold()) {
          disarm();
        } else if (gated() && downXY && e.type === 'pointerup'
                   && Math.abs(e.clientX - downXY.x) + Math.abs(e.clientY - downXY.y) < 10) {
          arm(8000);                          // ťuknutie do kamery = spúšť na obrazovke
        }
        downXY = null;
        delete pts[e.pointerId];
        var k = Object.keys(pts);
        startB = box();
        if (k.length === 1) { startP = pts[k[0]]; } else { startDist = 0; }
        if (k.length === 2) { startDist = dist(pts[k[0]], pts[k[1]]); }
      }
      wrap.addEventListener('pointerup', up);
      wrap.addEventListener('pointercancel', up);
      function dist(a, b) { return Math.hypot(a.x - b.x, a.y - b.y); }

      var rsS = null;
      rs.addEventListener('pointerdown', function (e) {
        rs.setPointerCapture(e.pointerId);
        rsS = { x: e.clientX, y: e.clientY, b: box() };
      });
      rs.addEventListener('pointermove', function (e) {
        if (!rsS) { return; }
        var b = clamp({ x: rsS.b.x, y: rsS.b.y, w: rsS.b.w + e.clientX - rsS.x, h: rsS.b.h + e.clientY - rsS.y });
        P.set('bW', b.w); P.set('bH', b.h);
        place();
      });
      rs.addEventListener('pointerup', function () { rsS = null; });

      /* zbalená bublina */
      mini = el('div', 'sk-mini', '📷');
      mini.setAttribute('aria-label', 'Kamera');
      var mS = null, moved = false;
      mini.addEventListener('pointerdown', function (e) {
        mini.setPointerCapture(e.pointerId);
        mS = { x: e.clientX, y: e.clientY, l: parseInt(mini.style.left, 10), t: parseInt(mini.style.top, 10) };
        moved = false;
      });
      mini.addEventListener('pointermove', function (e) {
        if (!mS) { return; }
        var dx = e.clientX - mS.x, dy = e.clientY - mS.y;
        if (Math.abs(dx) + Math.abs(dy) > 8) { moved = true; }
        if (moved) { P.set('mX', mS.l + dx); P.set('mY', mS.t + dy); place(); }
      });
      mini.addEventListener('pointerup', function () {
        if (mS && !moved) { setMin(false); }
        mS = null;
      });
      window.addEventListener('resize', function () { if (wrap) { place(); } });
    }

    function setMin(v) {
      P.set('bMin', v);
      wrap.style.display = v ? 'none' : 'block';
      mini.style.display = v ? 'flex' : 'none';
      if (v) { stop(); } else { start(); }
    }

    function start() {
      if (!enabled || (mode() === 2 ? !shot : P.get('bMin', false))) { return; }
      if (stream) { return; }
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        permBtn.textContent = 'Kamera v tomto prehliadači nie je dostupná (treba HTTPS).';
        permBtn.style.display = 'block';
        return;
      }
      permBtn.style.display = 'none';
      navigator.mediaDevices.getUserMedia({
        audio: false,
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }
      }).then(function (s) {
        if (!enabled || (mode() === 2 ? !shot : P.get('bMin', false))) { s.getTracks().forEach(function (t) { t.stop(); }); return; }
        stream = s;
        track = s.getVideoTracks()[0];
        video.srcObject = s;
        video.play().catch(function () { /* spustí sa po ťuknutí */ });
        applyTorch();
        initDetector().then(loop);
      }).catch(function (e) {
        permBtn.textContent = e && e.name === 'NotAllowedError'
          ? 'Povoliť kameru (v nastaveniach prehliadača)' : 'Kameru sa nepodarilo spustiť – ťuknite znova';
        permBtn.style.display = 'block';
      });
    }
    function stop() {
      loopOn = false;
      if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); }
      stream = null;
      track = null;
      if (video) { video.srcObject = null; }
    }
    function caps() {
      try { return track && track.getCapabilities ? track.getCapabilities() : {}; } catch (e) { return {}; }
    }
    function applyTorch() {
      var on = P.get('torch', false);
      torchBtn.className = 'cb tl' + (on ? ' on' : '');
      if (!track) { return; }
      if (!caps().torch) {
        if (on) { toast('Svetlo táto kamera alebo prehliadač neovláda.'); P.set('torch', false); torchBtn.className = 'cb tl'; }
        return;
      }
      track.applyConstraints({ advanced: [{ torch: on }] }).catch(function () { /* nepodporované */ });
    }
    function setTorch(v) { P.set('torch', v); applyTorch(); }

    function initDetector() {
      if (detector || zx) { return Promise.resolve(); }
      if ('BarcodeDetector' in window) {
        return Promise.resolve(window.BarcodeDetector.getSupportedFormats ? window.BarcodeDetector.getSupportedFormats() : [])
          .then(function (f) {
            detector = f && f.length ? new window.BarcodeDetector({ formats: f }) : new window.BarcodeDetector();
          }).catch(function () { return loadZx(); });
      }
      return loadZx();
    }
    function loadZx() {
      return new Promise(function (res) {
        if (window.ZXing) { zxInit(); res(); return; }
        var s = document.createElement('script');
        s.src = 'assets/zxing.min.js?v=0.21.3';
        s.onload = function () { zxInit(); res(); };
        s.onerror = function () { permBtn.textContent = 'Čítanie kódov kamerou sa nenačítalo.'; permBtn.style.display = 'block'; res(); };
        document.head.appendChild(s);
      });
    }
    function zxInit() {
      if (!window.ZXing) { return; }
      var Z = window.ZXing;
      var hints = new Map();
      hints.set(Z.DecodeHintType.TRY_HARDER, true);
      zx = new Z.MultiFormatReader();
      zx.setHints(hints);
      canvas = document.createElement('canvas');
      ctx = canvas.getContext('2d', { willReadFrequently: true });
    }
    function loop() {
      if (loopOn) { return; }
      loopOn = true;
      var busy = false;
      (function tick() {
        if (!loopOn) { return; }
        setTimeout(tick, detector ? 120 : 220);
        if (busy || !stream || video.readyState < 2 || Date.now() < pauseUntil || dlgOpenWithInput()) { return; }
        busy = true;
        detect().then(function (code) {
          busy = false;
          if (code) { found(code); }
        }).catch(function () { busy = false; });
      })();
    }
    function dlgOpenWithInput() {
      var a = document.activeElement;
      return dlgOpen > 0 && a && a.tagName === 'INPUT';
    }
    function detect() {
      if (detector) {
        return detector.detect(video).then(function (r) { return r && r.length ? r[0].rawValue : ''; });
      }
      if (!zx) { return Promise.resolve(''); }
      var w = video.videoWidth, h = video.videoHeight;
      if (!w || !h) { return Promise.resolve(''); }
      var sc = Math.min(1, 800 / w);
      canvas.width = Math.round(w * sc);
      canvas.height = Math.round(h * sc);
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      try {
        var Z = window.ZXing;
        var src = new Z.HTMLCanvasElementLuminanceSource(canvas);
        var bmp = new Z.BinaryBitmap(new Z.HybridBinarizer(src));
        var res = zx.decode(bmp);
        return Promise.resolve(res ? res.getText() : '');
      } catch (e) {
        return Promise.resolve('');
      }
    }
    function found(code) {
      code = String(code).trim();
      if (!code) { return; }
      if (gated() && !armed) { return; }     // bez stlačenej spúšte sa nečíta – nevezme susedný kód
      var now = Date.now();
      if (code === lastCode && now - lastAt < 2500) { return; }
      lastCode = code;
      lastAt = now;
      pauseUntil = now + 700;
      hit.className = 'hit on';
      setTimeout(function () { hit.className = 'hit'; }, 450);
      if (cur && !dlgOpen) { cur.deliver(code); }
      if (gated() && !hold()) {              // jedno stlačenie = jeden kód (pri držaní číta ďalej)
        armed = false;
        clearTimeout(disarmT);
        if (shot) { setTimeout(endShot, 500); }
        showState();
      }
    }

    return {
      /** Zobrazí bublinu na obrazovkách so skenovaním (ak je zapnutá). */
      attach: function (has) {
        if (!has && shot) { endShot(); }
        enabled = has && (P.get('bOn', false) || mode() === 2);
        if (!wrap) {
          if (!enabled) { return; }
          build();
          document.body.appendChild(wrap);
          document.body.appendChild(mini);
        }
        if (!enabled) {
          wrap.style.display = 'none';
          mini.style.display = 'none';
          stop();
          return;
        }
        place();
        torchBtn.className = 'cb tl' + (P.get('torch', false) ? ' on' : '');
        showState();
        if (mode() === 2) {
          wrap.style.display = shot ? 'block' : 'none';
          mini.style.display = 'none';
          if (!shot) { stop(); }
          return;
        }
        var m = P.get('bMin', false);
        wrap.style.display = m ? 'none' : 'block';
        mini.style.display = m ? 'flex' : 'none';
        if (!m) { start(); }
      },
      /** hardvérová spúšť (nastavuje sa v Nastaveniach) */
      triggerDown: function () {
        downAt = Date.now();
        if (mode() === 2) { shotStart(); return; }
        if (!wrap || !enabled) { this.open(); }
        if (P.get('bMin', false)) { setMin(false); }
        if (hold()) { arm(120000); } else if (gated()) { arm(8000); }
      },
      triggerUp: function () {
        if (hold()) { disarm(); return; }
        if (armed && Date.now() - downAt > 450) {   // podržanie: číta, kým sa tlačidlo drží
          clearTimeout(disarmT);
          disarmT = setTimeout(disarm, 250);
        }
      },
      changed: function () { if (wrap) { endShot(); showState(); } if (cur) { this.attach(cur.hasScan()); } },
      open: function () {
        if (mode() === 2) { shotStart(); return; }
        enabled = true;
        if (!wrap) { build(); document.body.appendChild(wrap); document.body.appendChild(mini); }
        place();
        setMin(false);
      },
      pause: function () { stop(); },
      resume: function () { if (enabled && wrap && !P.get('bMin', false)) { start(); } },
      refresh: function () { if (wrap) { place(); showState(); } }
    };
  })();

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { Bubble.pause(); } else { Bubble.resume(); wake(); if (cur) { cur.onResume(); } }
  });

  /* hardvérová spúšť: tlačidlo zvolené v Nastaveniach ovláda kameru (ako v aplikácii) */
  function keyId(e) { return e.code || (e.keyCode ? 'k' + e.keyCode : e.key || ''); }
  var trigCatch = null;              // Nastavenia práve čakajú na tlačidlo
  window.addEventListener('keydown', function (e) {
    if (trigCatch) { e.preventDefault(); e.stopPropagation(); if (!e.repeat) { trigCatch(e); } return; }
    var k = P.get('trigKey', '');
    if (!k || keyId(e) !== k || !cur || !cur.hasScan() || dlgOpen) { return; }
    e.preventDefault();
    e.stopPropagation();
    if (!e.repeat) { beep('trigger'); Bubble.triggerDown(); }
  }, true);
  window.addEventListener('keyup', function (e) {
    if (trigCatch) { e.preventDefault(); return; }
    var k = P.get('trigKey', '');
    if (!k || keyId(e) !== k) { return; }
    e.preventDefault();
    e.stopPropagation();
    Bubble.triggerUp();
  }, true);

  /* čítačka v režime klávesnice: písanie mimo poľa ide do poľa na sken */
  document.addEventListener('keydown', function (e) {
    if (dlgOpen || !cur) { return; }
    var a = document.activeElement;
    if (a && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT')) { return; }
    if (cur.onKey && cur.onKey(e)) { e.preventDefault(); return; }
    if (cur.scan && e.key && e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) { cur.focusScan(); }
  });

  /* obrazovka nezhasne počas práce (ak to prehliadač dovolí) */
  var lock = null;
  function wake() {
    if (!P.get('keep', true) || !navigator.wakeLock || document.hidden) { return; }
    if (lock) { return; }
    navigator.wakeLock.request('screen').then(function (l) {
      lock = l;
      l.addEventListener('release', function () { lock = null; });
    }).catch(function () { /* nepovolené */ });
  }
  /* celá obrazovka a na výšku – prehliadač to dovolí až po ťuknutí */
  function fullScreen() {
    if (!P.get('full', true) || document.fullscreenElement || !document.documentElement.requestFullscreen) { return; }
    if (!/Android|iPhone|iPad|Mobile/i.test(navigator.userAgent)) { return; }
    document.documentElement.requestFullscreen({ navigationUI: 'hide' }).then(function () {
      if (screen.orientation && screen.orientation.lock) { screen.orientation.lock('portrait').catch(function () { /* nič */ }); }
    }).catch(function () { /* nič */ });
  }
  document.addEventListener('pointerup', function () { fullScreen(); wake(); }, { passive: true });

  /* ==================================================================
     OBRAZOVKY
     ================================================================== */

  /* ---------------- PRIHLÁSENIE ---------------- */
  function LoginScreen(msg) {
    Screen.call(this, { back: false });
    var s = this;
    s.name = 'Login';
    s.setTitles(brandName() + ' Skener', 'Prihlásenie');
    var logo = el('img', 'sk-logo');
    logo.src = P.get('brandLogo', '') || 'assets/icon-192.png';
    logo.alt = '';
    logo.style.objectFit = 'contain';
    s.body.appendChild(logo);
    /* značku inštalácie si skener vypýta hneď – pred prihlásením */
    request('brand', 'GET', {}).then(function (r) {
      brandFrom(r);
      if (r && r.brand) {
        logo.src = r.brand.logo || 'assets/icon-192.png';
        s.setTitles(brandName() + ' Skener', 'Prihlásenie');
        var mode = r.brand.login === 'password' ? 'password' : 'pin';
        if (mode !== P.get('loginMode', 'pin')) { P.set('loginMode', mode); setScreen(new LoginScreen(msg), true); }
      }
    });
    if (P.get('loginMode', 'pin') === 'pin') { s.buildPin(msg); return; }
    s.body.appendChild(s.section('Prihlasovacie meno'));
    s.login = el('input', 'sk-field');
    s.login.placeholder = 'meno alebo e-mail';
    s.login.autocomplete = 'username';
    s.login.autocapitalize = 'off';
    s.login.value = P.get('lastLogin', '');
    s.body.appendChild(s.login);
    s.body.appendChild(s.btn('Vybrať zo zoznamu používateľov', 'sec small', function () { s.pickUser(); }));
    s.body.appendChild(s.section('Heslo'));
    s.pass = el('input', 'sk-field');
    s.pass.type = 'password';
    s.pass.placeholder = 'heslo';
    s.pass.autocomplete = 'current-password';
    s.pass.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); s.doLogin(); } });
    s.login.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); s.pass.focus(); } });
    s.body.appendChild(s.pass);
    s.body.appendChild(s.btn('Prihlásiť sa', '', function () { s.doLogin(); }));
    s.body.appendChild(s.btn('Nastavenia skenera', 'sec', function () { push(new SettingsScreen()); }));
    var dl = el('a', 'sk-link', 'Stiahnuť aplikáciu pre Android');
    dl.href = '../apk.php';
    dl.style.cssText = 'display:block;text-align:center;padding:14px 0 4px';
    s.body.appendChild(dl);
    if (msg) { s.msgWarn(msg); }
  }
  inherit(LoginScreen);
  /* prihlásenie len PINom: zoznam ľudí na obrazovke (ťuk → PIN), inak napísať meno */
  LoginScreen.prototype.buildPin = function (msg) {
    var s = this;
    s.body.appendChild(s.section('Kto sa prihlasuje?'));
    var list = el('div', '', '');
    list.appendChild(el('div', 't14 mut', 'Načítavam zoznam…'));
    s.body.appendChild(list);
    request('users', 'GET', {}).then(function (r) {
      list.innerHTML = '';
      var us = (r && r.ok && r.users) || [];
      if (!us.length) {
        list.appendChild(el('div', 't14 mut', r && r.why === 'off' ? 'Zoznam mien správca vypol – napíšte meno nižšie.'
          : 'Zoznam mien sa ukáže, keď sa na tomto zariadení raz prihlásite. Teraz napíšte meno nižšie.'));
        return;
      }
      var last = P.get('lastLogin', '');
      us.forEach(function (u) {
        list.appendChild(s.btn(u.name, u.login === last ? '' : 'sec', function () { s.pinLogin(u); }));
      });
    });
    s.body.appendChild(s.section('Iné meno'));
    s.login = el('input', 'sk-field');
    s.login.placeholder = 'prihlasovacie meno';
    s.login.autocomplete = 'off';
    s.login.autocapitalize = 'off';
    function typed() {
      var l = s.login.value.trim();
      if (!l) { s.msgWarn('Napíšte prihlasovacie meno.'); return; }
      s.login.blur();
      s.pinLogin({ login: l, name: l });
    }
    s.login.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); typed(); } });
    s.body.appendChild(s.login);
    s.body.appendChild(s.btn('Pokračovať na PIN', 'sec', typed));
    s.body.appendChild(s.btn('Nastavenia skenera', 'sec', function () { push(new SettingsScreen()); }));
    if (msg) { s.msgWarn(msg); }
  };
  LoginScreen.prototype.focusScan = function () {
    if (dlgOpen || !this.pass) { return; }
    (this.login.value ? this.pass : this.login).focus();
  };
  /* zoznam ľudí zo systému – len na zaregistrovanom zariadení (inak server pošle prázdny zoznam) */
  LoginScreen.prototype.pickUser = function () {
    var s = this;
    request('users', 'GET', {}).then(function (r) {
      var list = (r && r.ok && r.users) || [];
      if (!list.length) {
        s.msgWarn(r && r.why === 'off' ? 'Zoznam používateľov správca vypol – zadajte meno.'
          : 'Zoznam sa zobrazí, keď sa na tomto zariadení raz prihlásite na sklad.');
        return;
      }
      dialog({
        title: 'Kto sa prihlasuje?',
        items: list.map(function (u) { return u.name + (u.name !== u.login ? '  (' + u.login + ')' : ''); }),
        onItem: function (i) {
          s.login.value = list[i].login;
          P.set('lastLogin', list[i].login);
          if (list[i].pin) { setTimeout(function () { s.pinLogin(list[i]); }, 150); return; }
          setTimeout(function () { s.pass.focus(); }, 120);
        },
        buttons: [['Zavrieť', null]], single: 'sec'
      });
    });
  };
  LoginScreen.prototype.pinLogin = function (u) {
    var s = this;
    pinPad({ title: u.name, sub: 'Zadajte PIN (4 číslice).',
      onPin: function (pin, pad) {
        request('login', 'POST', { login: u.login, pin: pin }).then(function (r) {
          brandFrom(r);
          if (!r || !r.ok) { pad.error((r && r.error) || 'Prihlásenie sa nepodarilo.'); return; }
          pad.close();
          s.loggedIn(u.login, r, pin);
        });
      } });
  };
  LoginScreen.prototype.loggedIn = function (l, r, pin) {
    var s = this;
    P.set('lastLogin', l);
    P.set('token', r.token);
    P.set('userName', r.name || '');
    if (s.pass) { s.pass.value = ''; }
    function go() { stack = []; setScreen(new MenuScreen(), true); }
    if (r.pin_change && pin) { pinChange(s, pin, true, go); return; }
    go();
  };
  LoginScreen.prototype.doLogin = function () {
    var s = this;
    var l = s.login.value.trim(), p = s.pass.value;
    if (!l || !p) { s.msgWarn('Zadajte meno aj heslo.'); return; }
    s.post('login', { login: l, password: p }, function (r) {
      brandFrom(r);
      if (s.failed(r)) { return; }
      s.loggedIn(l, r, '');
    });
  };

  /* ---------------- MENU ---------------- */
  function MenuScreen() {
    Screen.call(this, { back: false });
    var s = this;
    s.name = 'Menu';
    s.setTitles(brandName(), P.get('userName', ''));
    s.note = el('div', 'sk-note');
    s.grid = el('div', 'sk-grid');
    add(s.body, s.note, s.grid);
    s.body.appendChild(s.btn('Nastavenia a diagnostika', 'sec small', function () { push(new SettingsScreen()); }));
    if (!/WMSAPP|RGAWMS/i.test(navigator.userAgent)) {
      s.body.appendChild(s.btn('Stiahnuť aplikáciu pre Android', 'sec small', function () { location.href = '../apk.php'; }));
    }
    s.actions = [];
  }
  inherit(MenuScreen);
  MenuScreen.prototype.onResume = function () {
    var s = this;
    s.get('me', {}, function (r) {
      brandFrom(r);
      if (s.failed(r)) { s.build(null); return; }
      if (r.pin && r.pin['default'] && !pinAsked) {
        /* prihlásený ešte pred zavedením PINu – najprv vlastný PIN */
        pinAsked = true;
        pinChange(s, '1111', true, function () { pinAsked = false; s.onResume(); });
      }
      P.set('cid', r.company_id || 0);
      P.set('wid', r.warehouse_id || 0);
      var wh = '';
      (r.warehouses || []).forEach(function (w) { if (w.id === r.warehouse_id) { wh = w.code + ' ' + w.name; } });
      P.set('whLabel', wh);
      P.set('userName', r.name || '');
      P.set('manual', !r.rights || r.rights.MAN !== false);
      s.setTitles(brandName(), (r.name || '') + (wh ? ' · sklad ' + wh : ''));
      var pr = r.problem || null;
      if (pr) {
        s.msgErr(pr.title + ': ' + pr.text);
        if (s.lastProblem !== pr.code + pr.text) {
          s.lastProblem = pr.code + pr.text;
          dialog({ title: pr.title, message: pr.text, buttons: [['Rozumiem', null]] });
        }
      } else if (r.device_error) { s.msgErr(r.device_error); } else { s.lastProblem = ''; s.msgClear(); }
      /* pri probléme s licenciou alebo zariadením sa nedá robiť nič; pri chýbajúcich právach len zmeniť sklad */
      s.build(pr && pr.code !== 'no_rights' && pr.code !== 'warehouse' ? null : (pr ? null : r));
    });
  };
  MenuScreen.prototype.build = function (me) {
    var s = this;
    s.grid.innerHTML = '';
    s.actions = [];
    var rt = (me && me.rights) || {};
    if (rt.PR) { s.tile('Príjem', 'kontrola príjmu', false, function () { push(new TasksScreen('PR')); }); }
    if (rt.VY) { s.tile('Výdaj', 'vychystávanie', false, function () { push(new TasksScreen('VY')); }); }
    if (rt.PP) { s.tile('Prevod', 'prevodky', false, function () { push(new TasksScreen('PP')); }); }
    if (rt.PP) { s.tile('Zmena umiestnenia', 'presun tovaru', false, function () { push(new MoveScreen()); }); }
    if (rt.KO) { s.tile('Kontrola', 'čo je kde', false, function () { push(new CheckScreen()); }); }
    if (rt.INV && me && me.inv_running) { s.tile('Inventúra', 'počítanie', false, function () { push(new InvScreen()); }); }
    s.tile('Zmena skladu', P.get('whLabel', ''), false, function () { push(new WarehouseScreen()); });
    s.tile('Odhlásenie', null, true, function () { s.logout(); });
    s.note.textContent = s.actions.length <= 2 ? '' : 'Vyberte činnosť – ťuknutím alebo číslom na čítačke.';
  };
  MenuScreen.prototype.tile = function (label, sub, accent, fn) {
    var n = this.actions.length + 1;
    this.actions.push(fn);
    var t = el('button', 'sk-tile' + (accent ? ' accent' : ''));
    add(t, el('div', 'n', String(n)), el('div', 'lb', label), sub ? el('div', 'sb', sub) : null);
    t.onclick = fn;
    this.grid.appendChild(t);
  };
  MenuScreen.prototype.onKey = function (e) {
    var k = parseInt(e.key, 10);
    if (k >= 1 && k <= 9 && k <= this.actions.length) { this.actions[k - 1](); return true; }
    return false;
  };
  MenuScreen.prototype.logout = function () {
    var s = this;
    confirmDlg('Odhlásiť sa zo skenera?', 'Odhlásiť', function () {
      s.post('logout', {}, function () {
        P.set('token', '');
        stack = [];
        setScreen(new LoginScreen(), true);
      });
    });
  };

  /* ---------------- ZMENA SKLADU ---------------- */
  function WarehouseScreen() {
    Screen.call(this);
    var s = this;
    s.name = 'Warehouse';
    s.setTitles('Zmena skladu', P.get('whLabel', ''));
    s.bottom.appendChild(s.btn('Nastavenia skenera', 'sec', function () { push(new SettingsScreen()); }));
  }
  inherit(WarehouseScreen);
  WarehouseScreen.prototype.onResume = function () { this.load(); };
  WarehouseScreen.prototype.load = function () {
    var s = this;
    s.get('me', {}, function (r) {
      brandFrom(r);
      s.body.innerHTML = '';
      if (s.failed(r)) { return; }
      var cs = r.companies || [];
      if (cs.length > 1) {
        s.body.appendChild(s.section('Spoločnosť'));
        cs.forEach(function (c) {
          var card = s.card(c.id === r.company_id ? 'mark' : '', function () {
            P.set('cid', c.id); P.set('wid', 0); s.load();
          });
          card.appendChild(el('div', 't20', c.name));
          s.body.appendChild(card);
        });
      }
      s.body.appendChild(s.section('Sklad'));
      var ws = r.warehouses || [];
      if (!ws.length) { s.body.appendChild(s.empty('Nemáte pridelený žiadny sklad.')); return; }
      ws.forEach(function (w) {
        var card = s.card('tall' + (w.id === r.warehouse_id ? ' mark' : ''), function () {
          P.set('wid', w.id);
          P.set('whLabel', w.code + ' ' + w.name);
          s.get('me', {}, function (r2) {
            brandFrom(r2);
            if (r2.device_error) { s.msgErr(r2.device_error); return; }
            beep('ok');
            finish();
          });
        });
        add(card, el('div', 't22', w.code), el('div', 't16 mut', w.name));
        s.body.appendChild(card);
      });
    });
  };

  /* ---------------- ZOZNAM DOKLADOV ---------------- */
  function TasksScreen(group) {
    Screen.call(this);
    var s = this;
    s.name = 'Tasks';
    s.group = group === 'VY' || group === 'PP' ? group : 'PR';
    s.type = s.group;
    s.setTitles(s.group === 'PR' ? 'Príjem' : s.group === 'PP' ? 'Prevod' : 'Výdaj', P.get('whLabel', ''));
    s.addScanField(s.body, 'Naskenujte číslo dokladu');
    s.chips = el('div', 'sk-chips');
    s.list = el('div');
    add(s.body, s.chips, s.list);
    s.buildChips();
  }
  inherit(TasksScreen);
  TasksScreen.prototype.buildChips = function () {
    var s = this;
    s.chips.innerHTML = '';
    if (s.group === 'PP') { return; }   /* prevod má len prevodky – bez prepínača */
    var opts = s.group === 'PR' ? [['PR', 'Príjemky'], ['VO', 'Vratky od odberateľov']]
      : [['VY', 'Výdajky'], ['VD', 'Vratky dodávateľom']];
    opts.forEach(function (o) {
      var b = s.btn(o[1], o[0] === s.type ? '' : 'sec', function () { s.type = o[0]; s.buildChips(); s.load(); });
      s.chips.appendChild(b);
    });
  };
  TasksScreen.prototype.onResume = function () { this.load(); };
  TasksScreen.prototype.load = function () {
    var s = this;
    s.get('tasks', { t: s.type }, function (r) {
      s.list.innerHTML = '';
      if (s.failed(r)) { return; }
      var ts = r.tasks || [];
      if (!ts.length) { s.list.appendChild(s.empty('Nič nečaká na vybavenie.')); return; }
      ts.forEach(function (t) {
        var card = s.card(t.busy ? 'busy' : '', function () { push(new TaskScreen(t.id)); });
        card.appendChild(s.row([el('div', 't22', t.number)], (t.progress || 0) + ' %',
          't20' + ((t.progress || 0) >= 100 ? ' okc' : '')));
        card.appendChild(el('div', 't16 mut', (t.date || '') + (t.partner ? ' · ' + t.partner : '') + ' · ' + (t.items || 0) + ' pol.'));
        if (t.busy) { card.appendChild(el('div', 't16 b backc', 'Vybavuje ' + t.busy)); }
        s.list.appendChild(card);
      });
    });
  };
  TasksScreen.prototype.onScan = function (code) {
    var s = this;
    s.get('tasks', { t: s.type }, function (r) {
      var ts = r.tasks || [];
      for (var i = 0; i < ts.length; i++) {
        if (String(ts[i].number).toLowerCase() === code.toLowerCase()) { beep('ok'); push(new TaskScreen(ts[i].id)); return; }
      }
      s.msgErr('Doklad ' + code + ' medzi otvorenými nie je.');
    });
  };

  /* ---------------- VYBAVENIE DOKLADU ---------------- */
  function TaskScreen(id) {
    Screen.call(this);
    var s = this;
    s.name = 'Task';
    s.id = id;
    s.task = null;
    s.ctxLocId = 0;
    s.ctxLoc = '';
    s.pendingItem = 0;
    s.force = false;
    s.left = false;
    s.setTitles('Doklad', P.get('whLabel', ''));
    s.addScanField(s.body, 'Naskenujte regál alebo tovar');
    s.locBar = el('div', 'sk-bar click');
    s.locBar.onclick = function () { s.ctxLocId = 0; s.ctxLoc = ''; s.pendingItem = 0; s.paintLoc(); };
    s.next = el('div', 'sk-bar ink');
    s.next.style.display = 'none';
    s.lines = el('div');
    add(s.body, s.locBar, s.next, s.lines);
    s.bottom.appendChild(s.btn('Ukončiť doklad', 'ok', function () { s.finishTask(false); }));
    s.paintLoc();
    s.loaded = false;
  }
  inherit(TaskScreen);
  TaskScreen.prototype.onResume = function () { if (!this.loaded) { this.loaded = true; this.load(); } };
  TaskScreen.prototype.load = function () {
    var s = this;
    s.get('task', { id: s.id, force: s.force ? 1 : 0 }, function (r) {
      if (r.code === 'busy') {
        dialog({ title: 'Doklad práve vybavuje kolega', message: r.error, cancelable: false,
          buttons: [['Späť', function () { s.left = true; finish(); }], ['Prevziať', function () { s.force = true; s.load(); }]] });
        return;
      }
      if (s.failed(r)) { return; }
      s.render(r.task);
    });
  };
  TaskScreen.prototype.inbound = function () { return this.task && this.task.dir === 'in'; };
  TaskScreen.prototype.paintLoc = function () {
    var s = this;
    if (!s.ctxLoc) {
      s.locBar.textContent = s.pendingItem > 0 ? (s.inbound() ? 'Naskenujte regál, kam tovar ukladáte' : 'Naskenujte regál, odkiaľ tovar beriete')
        : 'Regál: nenaskenovaný';
      s.locBar.className = 'sk-bar click ' + (s.pendingItem > 0 ? 'back' : 'idle');
    } else {
      s.locBar.textContent = 'Regál: ' + s.ctxLoc + '   ✕';
      s.locBar.className = 'sk-bar click mark';
    }
  };
  TaskScreen.prototype.render = function (t) {
    var s = this;
    if (!t) { return; }
    s.task = t;
    s.setTitles((t.type_name || '') + ' ' + (t.number || ''), (t.partner ? t.partner + ' · ' : '') + (t.progress || 0) + ' % hotovo');
    s.lines.innerHTML = '';
    var ls = t.lines || [];
    if (!ls.length) {
      s.lines.appendChild(s.empty(t.can_add ? 'Doklad je zatiaľ prázdny. Naskenujte tovar a zadajte množstvo – pridá sa na doklad.'
        : 'Doklad nemá položky.'));
      s.next.style.display = 'none';
      return;
    }
    /* trasa: prvý nevybavený riadok (server ich radí podľa regálov) */
    var nx = null;
    ls.forEach(function (l) { if (!nx && l.picked < l.qty - 0.0005) { nx = l; } });
    if (nx) {
      var nl = nx.plan && nx.plan.length ? nx.plan[0].loc : (nx.loc || nx.suggest);
      s.next.textContent = 'Ďalej: ' + (nl ? 'regál ' + nl + (nx.loc || (nx.plan && nx.plan.length) ? '' : ' (návrh)') + ' · ' : '') + nx.code
        + (nx.plan && nx.plan.length ? ' · vezmite ' + qty(nx.plan[0].qty) : ' · zostáva ' + qty(nx.qty - nx.picked)) + ' ' + nx.unit;
      s.next.style.display = 'block';
    } else {
      s.next.style.display = 'none';
    }
    ls.forEach(function (l) {
      var q = Number(l.qty) || 0, p = Number(l.picked) || 0;
      var done = p >= q - 0.0005, part = p > 0 && !done;
      var card = s.card(done ? 'ok' : (part ? 'part' : ''));
      var where = (l.loc || '') + (l.target ? ' → ' + l.target : '');
      card.appendChild(s.row([el('div', 't20', l.code), el('div', 't16', l.name),
        where.trim() ? el('div', 't16 b mut', 'Regál ' + where.trim()) : null,
        !done && l.plan && l.plan.length ? planEl(l) :
        (!where.trim() && l.suggest ? el('div', 't16 b backc', 'Návrh: regál ' + l.suggest + (l.suggest_why ? ' · ' + l.suggest_why : '')) : null),
        !done && Number(l.short) > 0 ? el('div', 't15 b badc', 'Na sklade chýba ' + qty(l.short) + ' ' + l.unit) : null,
        l.added ? el('div', 't14 b mut', '＋ pridané skenerom') : null],
        l.added ? qty(p) : qty(p) + ' / ' + qty(q), 't22' + (done ? ' okc' : '')));
      var u = el('div', 't14 mut', l.unit);
      u.style.textAlign = 'right';
      card.appendChild(u);
      var timer = null, long = false;
      card.addEventListener('pointerdown', function () {
        long = false;
        timer = setTimeout(function () { long = true; s.lineMenu(l.id); }, 600);
      });
      ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) {
        card.addEventListener(ev, function () { clearTimeout(timer); });
      });
      card.addEventListener('contextmenu', function (e) { e.preventDefault(); });
      card.onclick = function () {
        if (long) { return; }
        if (p > 0.0005) { s.lineMenu(l.id); } else { s.pickLine(l.id); }
      };
      s.lines.appendChild(card);
    });
  };
  TaskScreen.prototype.line = function (itemId) {
    var ls = (this.task && this.task.lines) || [];
    for (var i = 0; i < ls.length; i++) { if (ls[i].id === itemId) { return ls[i]; } }
    return null;
  };
  TaskScreen.prototype.onScan = function (code) {
    var s = this;
    s.post('task_scan', { id: s.id, code: code, location_id: s.ctxLocId || 0 }, function (r) {
      if (s.failed(r)) { return; }
      if (r.kind === 'document') {
        beep('ok');
        request('task_leave', 'POST', { id: s.id });
        s.left = true;
        var next = new TaskScreen(r.id);
        cur.onLeave();
        cur = null;
        setScreen(next, true);
        return;
      }
      if (r.kind === 'location') {
        s.ctxLocId = r.location_id;
        s.ctxLoc = r.loc;
        s.paintLoc();
        s.msgOk('Regál ' + s.ctxLoc + ' · ' + (r.message || ''));
        if (s.pendingItem > 0) {
          var it = s.pendingItem;
          s.pendingItem = 0;
          s.paintLoc();
          s.pickLine(it);
        }
        return;
      }
      s.render(r.task);
      var ids = r.item_ids || [];
      if (!ids.length) { s.msgWarn('Položka je už vybavená.'); return; }
      var itemId = ids[0];
      ids.forEach(function (x) {
        var l = s.line(x);
        if (l && s.ctxLocId > 0 && l.location_id === s.ctxLocId) { itemId = x; }
      });
      var pack = Number(r.pack) || 0;
      if (pack > 0) {
        var l = s.line(itemId);
        var rem = l && !l.added ? Math.max(0, l.qty - l.picked) : pack;
        s.send(itemId, Math.min(pack, rem), 'add');
        return;
      }
      beep('ok');
      s.pickLine(itemId);
    });
  };
  /* odkiaľ a koľko vziať (výdaj) – „Vezmite: A-01 → 3 ks · B-02 → 5 ks" */
  function planEl(l) {
    var d = el('div', 't16 b backc');
    d.textContent = 'Vezmite: ' + l.plan.map(function (x) { return x.loc + ' → ' + qty(x.qty) + ' ' + l.unit; }).join(' · ');
    return d;
  }
  /* koľko je voľné na regáli pre tento riadok (null = nevie sa) */
  function availAt(l, locId) {
    if (!l.at) { return null; }
    var v = l.at[String(locId)];
    return v === undefined ? 0 : Number(v);
  }
  TaskScreen.prototype.pickLine = function (itemId) {
    var s = this;
    var l = s.line(itemId);
    if (!l) { return; }
    /* výdaj: bez regálu sa nevie, odkiaľ kusy ubudnú – najprv sken regálu */
    if (!s.inbound() && s.ctxLocId === 0 && !(l.location_id > 0) && l.plan && l.plan.length && l.plan[0].location_id > 0) {
      s.pendingItem = itemId;
      s.paintLoc();
      s.msgWarn('Naskenujte regál, odkiaľ ' + l.code + ' beriete. Návrh: ' + l.plan[0].loc + ' → ' + qty(l.plan[0].qty) + ' ' + l.unit + '.');
      return;
    }
    if (s.inbound() && s.ctxLocId === 0) {
      if (!l.loc || l.loc === '-') {
        s.pendingItem = itemId;
        s.paintLoc();
        s.msgWarn('Naskenujte regál, kam ' + l.code + ' ukladáte.' + (l.suggest ? ' Návrh: regál ' + l.suggest + '.' : ''));
        return;
      }
    }
    var where = s.ctxLocId > 0 ? s.ctxLoc : (l.loc || '');
    if (l.added) {
      qtyDialog(l.code + ' – koľko ' + (s.inbound() ? 'ukladáte?' : 'beriete?'),
        l.name + '\n' + (s.inbound() ? 'Ukladá sa na: ' : 'Berie sa z: ') + (where ? 'regál ' + where : '—')
        + '\nUž na doklade: ' + qty(l.picked) + ' ' + l.unit + '\nTovar sa na doklad pridá.', 1, 0, '',
        function (q) { s.send(itemId, q, 'add'); });
      return;
    }
    var rem = Math.max(0, l.qty - l.picked);
    var info = l.name + '\n' + (s.inbound() ? 'Ukladá sa na: ' : 'Berie sa z: ') + (where ? 'regál ' + where : '—')
      + '\nNa doklade: ' + qty(l.qty) + ' ' + l.unit + '\nNaskenované: ' + qty(l.picked) + ' ' + l.unit
      + '\nZostáva: ' + qty(rem) + ' ' + l.unit;
    var def = rem;
    if (!s.inbound()) {
      var lid = s.ctxLocId > 0 ? s.ctxLocId : (l.location_id || 0);
      var av = availAt(l, lid);
      if (av !== null) {
        info += '\nNa regáli ' + (where || 'bez regálu') + ' je voľných: ' + qty(av) + ' ' + l.unit;
        def = Math.min(rem, av);
        if (av < rem - 0.0005 && l.plan && l.plan.length) {
          var other = l.plan.filter(function (x) { return x.location_id !== lid; });
          if (other.length) { info += '\nZvyšok vezmite z: ' + other.map(function (x) { return x.loc + ' ' + qty(x.qty); }).join(', '); }
        }
      }
    }
    qtyDialog(l.code + ' – koľko ' + (s.inbound() ? 'ukladáte?' : 'beriete?'), info, def, rem, 'Zvyšok',
      function (q) { s.send(itemId, q, 'add'); });
  };
  TaskScreen.prototype.lineMenu = function (itemId) {
    var s = this;
    var l = s.line(itemId);
    if (!l) { return; }
    var picked = Number(l.picked) || 0;
    dialog({
      title: l.code, sub: l.name,
      info: 'Na doklade: ' + qty(l.qty) + ' ' + l.unit + '\nNaskenované: ' + qty(picked) + ' ' + l.unit
        + (l.loc ? '\nRegál: ' + l.loc : ''),
      actions: [
        ['+', 'Pridať ďalšie kusy', 'k naskenovaným ' + qty(picked) + ' ' + l.unit, 'ok', function () { s.pickLine(itemId); }],
        ['✎', 'Opraviť množstvo', 'prepíše naskenované číslo', '', function () {
          qtyDialog(l.code + ' – koľko je naozaj naskenované?', l.name + '\nNa doklade: ' + qty(l.qty) + ' ' + l.unit
            + '\nTeraz naskenované: ' + qty(picked) + ' ' + l.unit, picked, l.added ? 0 : l.qty, 'Celé množstvo',
            function (q) { s.send(itemId, q, 'set'); });
        }],
        l.added ? ['✕', 'Odobrať z dokladu', 'riadok pridaný skenerom sa vymaže', 'bad', function () {
          confirmDlg('Odobrať ' + l.code + ' z dokladu?', 'Odobrať', function () {
            s.post('task_reset', { id: s.id, item_id: itemId }, function (r) {
              if (!s.failed(r)) { s.render(r.task); s.msgInfo(l.code + ' odobraté z dokladu.'); }
            });
          });
        }] : ['↺', 'Vynulovať riadok', 'naskenované na riadku sa zruší', 'bad', function () {
          confirmDlg('Vynulovať naskenované množstvo na ' + l.code + '?', 'Vynulovať', function () {
            s.post('task_reset', { id: s.id, item_id: itemId }, function (r) {
              if (!s.failed(r)) { s.render(r.task); s.msgInfo('Riadok vynulovaný.'); }
            });
          });
        }]],
      buttons: [['Zavrieť', null]], single: 'sec'
    });
  };
  TaskScreen.prototype.send = function (itemId, q, mode) {
    var s = this;
    var b = { id: s.id, item_id: itemId, qty: q, mode: mode, token: scanToken() };
    if (s.ctxLocId > 0) { b.location_id = s.ctxLocId; }
    s.post('task_pick', b, function (r) {
      if (r.code === 'needloc') { s.pendingItem = itemId; s.paintLoc(); s.msgWarn(r.error); return; }
      if (s.failed(r)) { return; }
      s.render(r.task);
      if (r.warn) { s.msgWarn(r.message); } else { s.msgOk(r.message); }
      if (s.task && s.task.progress >= 100) { s.msgOk('Všetko naskenované – doklad môžete ukončiť.'); }
    });
  };
  TaskScreen.prototype.finishTask = function (adjust, negOk) {
    var s = this;
    s.post('task_finish', { id: s.id, adjust: adjust ? 1 : 0, neg_ok: negOk ? 1 : 0 }, function (r) {
      if (r.code === 'negconfirm') {
        beep('err');
        dialog({ title: '⚠ Výdaj do mínusu', message: r.error, actions: [
          ['▶', 'Späť ku skenovaniu', 'doklad zostane otvorený', '', function () { }],
          ['−', 'Ukončiť aj do mínusu', 'zásoba pôjde do mínusu – vyrovná ju príjem alebo inventúra', 'bad',
            function () { s.finishTask(adjust, true); }]] });
        return;
      }
      if (r.code === 'short') {
        beep('warn');
        dialog({ title: 'Nie je všetko naskenované', message: r.error, actions: [
          ['▶', 'Pokračovať v skenovaní', 'doklad zostane otvorený', '', function () { }],
          ['✓', 'Ukončiť s naskenovaným', 'množstvá na doklade sa prispôsobia skutočnosti', 'ok', function () { s.finishTask(true, negOk); }]] });
        return;
      }
      if (s.failed(r)) { return; }
      beep('ok');
      dialog({ title: '✓ Hotovo', message: r.message, cancelable: false, buttons: [['OK', function () { s.left = true; finish(); }]] });
    });
  };
  TaskScreen.prototype.onBack = function () {
    if (!this.left) { this.left = true; request('task_leave', 'POST', { id: this.id }); }
    return true;
  };
  TaskScreen.prototype.expectKind = function () { return this.pendingItem > 0 ? 'location' : 'product'; };
  TaskScreen.prototype.lookupScope = function (q) { q.ctx = 'task'; q.ctx_id = this.id; };

  /* ---------------- ZMENA UMIESTNENIA ---------------- */
  function MoveScreen() {
    Screen.call(this);
    var s = this;
    s.name = 'Move';
    s.setTitles('Zmena umiestnenia', P.get('whLabel', ''));
    s.step = el('div', 'sk-bar ink');
    s.body.appendChild(s.step);
    s.addScanField(s.body, 'Naskenujte kód');
    s.out = el('div');
    s.body.appendChild(s.out);
    s.bottom.appendChild(s.btn('Začať odznova', 'sec', function () { s.reset(); }));
    s.lastQuery = '';
    s.reset();
  }
  inherit(MoveScreen);
  MoveScreen.prototype.reset = function () {
    this.si = 0; this.qty = 0; this.what = '';
    this.out.innerHTML = '';
    this.paint();
  };
  MoveScreen.prototype.paint = function () {
    if (!this.si) {
      this.step.textContent = '1 · Naskenujte tovar alebo regál, odkiaľ beriete';
      this.step.className = 'sk-bar ink';
    } else {
      this.step.textContent = '2 · Naskenujte CIEĽOVÝ regál pre ' + qty(this.qty) + ' × ' + this.what;
      this.step.className = 'sk-bar back';
    }
  };
  MoveScreen.prototype.onScan = function (code) {
    var s = this;
    if (s.si > 0) {
      s.post('move', { si: s.si, to: code, qty: s.qty }, function (r) {
        if (s.failed(r)) { return; }
        s.msgOk(r.message);
        var q = s.lastQuery;
        s.reset();
        if (q) { s.find(q, false); }
      });
      return;
    }
    s.find(code, true);
  };
  MoveScreen.prototype.find = function (code, sound) {
    var s = this;
    s.get('move_find', { code: code }, function (r) {
      s.out.innerHTML = '';
      if (s.failed(r)) { return; }
      s.lastQuery = code;
      if (sound) { beep('ok'); }
      s.out.appendChild(el('div', 't21', r.title));
      s.out.appendChild(s.section('Ťuknite na zásobu, ktorú presúvate'));
      (r.rows || []).forEach(function (x) {
        var free = Number(x.free) || 0;
        var card = s.card('', function () {
          qtyDialog(x.code + ' – koľko presúvate?', x.name + '\nZ regálu: ' + x.loc + '\nNa regáli: ' + qty(x.qty) + ' ' + x.unit
            + '\nVoľné: ' + qty(free) + ' ' + x.unit
            + ((Number(x.blocked) || 0) > 0 ? '\nBlokované: ' + qty(x.blocked) + ' – presunúť sa nedá' : ''), free, free, 'Všetko voľné', function (q) {
            if (q <= 0) { s.msgWarn('Zadajte množstvo väčšie ako 0.'); return; }
            s.si = x.si; s.qty = q; s.what = x.code;
            s.paint();
            s.focusScan();
            s.msgInfo('Teraz naskenujte cieľový regál.');
          });
        });
        card.appendChild(s.row([el('div', 't19', 'Regál ' + x.loc),
          el('div', 't15 mut', x.code + ' – ' + x.name + (x.batch ? ' · šarža ' + x.batch : ''))],
          qty(x.qty) + ' ' + x.unit, 't20'));
        var bl = Number(x.blocked) || 0, rs = Number(x.reserved) || 0;
        if (free < x.qty - 0.0005) {
          card.appendChild(el('div', 't14 b ' + (bl > 0 ? 'badc' : 'backc'), 'voľné ' + qty(free)
            + (bl > 0 ? ' · blokované ' + qty(bl) : '') + (rs > 0 ? ' · odložené ' + qty(rs) : '')));
        }
        s.out.appendChild(card);
      });
    });
  };
  MoveScreen.prototype.expectKind = function () { return this.what ? 'location' : 'any'; };
  MoveScreen.prototype.lookupScope = function (q) { q.ctx = 'stock'; };

  /* ---------------- KONTROLA ---------------- */
  function CheckScreen() {
    Screen.call(this);
    var s = this;
    s.name = 'Check';
    s.setTitles('Kontrola', P.get('whLabel', ''));
    s.addScanField(s.body, 'Naskenujte regál alebo tovar');
    s.out = el('div');
    s.body.appendChild(s.out);
    s.out.appendChild(s.empty('Naskenujte regál – ukáže sa, čo na ňom leží.\nNaskenujte tovar – ukáže sa, kde všade je.'));
  }
  inherit(CheckScreen);
  CheckScreen.prototype.onScan = function (code) {
    var s = this;
    s.get('check', { code: code }, function (r) {
      s.out.innerHTML = '';
      if (s.failed(r)) { return; }
      beep('ok');
      s.msgClear();
      s.out.appendChild(el('div', 't22', r.title));
      if (r.total) { s.out.appendChild(el('div', 't17 b mut', 'Spolu ' + r.total)); }
      var rows = r.rows || [];
      if (!rows.length) { s.out.appendChild(s.empty('Nič tu nie je.')); return; }
      s.out.appendChild(s.section(rows.length + (rows.length === 1 ? ' záznam' : ' záznamov')));
      rows.forEach(function (x) {
        var card = s.card('');
        card.style.cursor = 'default';
        card.appendChild(s.row([el('div', 't19', x.title), (x.sub || '').trim() ? el('div', 't15 mut', x.sub.trim()) : null],
          x.qty, 't21'));
        s.out.appendChild(card);
      });
    });
  };
  CheckScreen.prototype.lookupScope = function (q) { q.ctx = 'stock'; };

  /* ---------------- INVENTÚRA ---------------- */
  function InvScreen() {
    Screen.call(this);
    var s = this;
    s.name = 'Inv';
    s.invId = 0; s.blind = false; s.invName = '';
    s.locId = 0; s.loc = '';
    s.pProd = 0; s.pCode = ''; s.pUnit = ''; s.pQty = 0;
    s.setTitles('Inventúra', P.get('whLabel', ''));
    s.out = el('div');
    s.listInventories();
  }
  inherit(InvScreen);
  InvScreen.prototype.hasScan = function () { return this.invId > 0; };
  InvScreen.prototype.listInventories = function () {
    var s = this;
    s.body.innerHTML = '';
    s.bottom.innerHTML = '';
    s.scan = null;
    s.body.appendChild(s.out);
    Bubble.attach(false);
    s.get('inv_list', {}, function (r) {
      s.out.innerHTML = '';
      if (s.failed(r)) { return; }
      var l = r.inventories || [];
      if (!l.length) { s.out.appendChild(s.empty('Na tomto sklade práve nebeží žiadna inventúra.')); return; }
      s.out.appendChild(s.section('Vyberte inventúru'));
      l.forEach(function (x) {
        var card = s.card('tall', function () { s.open(x.id); });
        card.style.minHeight = '80px';
        add(card, el('div', 't22', x.number), el('div', 't16 mut', x.name + (x.blind ? ' · slepá' : '')));
        s.out.appendChild(card);
      });
    });
  };
  InvScreen.prototype.open = function (id) {
    var s = this;
    s.post('inv_open', { inv_id: id }, function (r) {
      if (s.failed(r)) { return; }
      var inv = r.inv || {};
      s.invId = inv.id; s.blind = !!inv.blind; s.invName = inv.number;
      s.setTitles('Inventúra ' + s.invName, (inv.counted || 0) + ' z ' + (inv.items || 0) + ' spočítaných' + (s.blind ? ' · slepá' : ''));
      s.body.innerHTML = '';
      s.locBar = el('div', 'sk-bar');
      s.body.appendChild(s.locBar);
      s.modeBtn = s.btn('', 'sec small', function () {
        P.set('invMode', P.get('invMode', 0) === 0 ? 1 : 0);
        s.pProd = 0;
        s.paintLoc();
      });
      s.modeBtn.style.margin = '0 0 10px';
      s.body.appendChild(s.modeBtn);
      s.recount = inv.recount || 0;
      if (s.recount > 0) {
        var rb = s.btn('Prepočítanie rozdielov (' + s.recount + ')', '', function () {
          push(new RecountScreen(s.invId, 'Inventúra ' + s.invName));
        });
        rb.style.cssText = 'background:var(--back);margin:0 0 10px';
        s.body.appendChild(rb);
      }
      s.addScanField(s.body, 'Naskenujte kód');
      s.out.innerHTML = '';
      s.body.appendChild(s.out);
      s.paintLoc();
      s.bottom.innerHTML = '';
      s.bottom.appendChild(s.pair(
        s.btn('Spočítané – oprava', '', function () { push(new InvCountedScreen(s.invId, 'Inventúra ' + s.invName)); }),
        s.btn('Iná inventúra', 'sec', function () {
          s.invId = 0; s.locId = 0; s.loc = '';
          s.setTitles('Inventúra', P.get('whLabel', ''));
          s.listInventories();
        })));
      Bubble.attach(true);
      s.focusScan();
    });
  };
  InvScreen.prototype.paintLoc = function () {
    var s = this;
    var flow = P.get('invMode', 0) === 1;
    if (s.modeBtn) {
      s.modeBtn.textContent = flow ? 'Postup: tovar → počet → regál  ·  zmeniť' : 'Postup: regál → tovar  ·  zmeniť';
    }
    if (flow) {
      if (!s.pProd) {
        s.locBar.textContent = '1 · Naskenujte tovar';
        s.locBar.className = 'sk-bar ink';
      } else {
        s.locBar.textContent = '2 · Naskenujte regál pre ' + qty(s.pQty) + ' ' + s.pUnit + ' × ' + s.pCode + '   ✕';
        s.locBar.className = 'sk-bar back click';
      }
      s.locBar.onclick = function () { s.pProd = 0; s.paintLoc(); };
      return;
    }
    s.locBar.onclick = null;
    if (!s.locId) {
      s.locBar.textContent = '1 · Naskenujte regál';
      s.locBar.className = 'sk-bar back';
    } else {
      s.locBar.textContent = 'Regál ' + s.loc + ' · naskenujte tovar';
      s.locBar.className = 'sk-bar mark';
    }
  };
  InvScreen.prototype.flowScan = function (code) {
    var s = this;
    if (!s.pProd) {
      s.post('inv_product', { code: code, inv_id: s.invId }, function (r) {
        if (s.failed(r)) { return; }
        beep('ok');
        var pack = Number(r.pack) || 0;
        qtyDialog(r.code + ' – koľko kusov?', r.name, pack > 0 ? pack : 1, 0, null, function (q) {
          if (q <= 0) { s.msgWarn('Zadajte množstvo väčšie ako 0.'); return; }
          s.pProd = r.product_id; s.pCode = r.code; s.pUnit = r.unit; s.pQty = q;
          s.paintLoc();
          s.focusScan();
          s.msgInfo('Teraz naskenujte regál, kde tovar leží.');
        });
      });
      return;
    }
    s.post('inv_put', { inv_id: s.invId, product_id: s.pProd, loc: code, qty: s.pQty, token: scanToken() }, function (r) {
      if (s.failed(r)) { return; }
      s.msgOk(r.message);
      s.pProd = 0;
      s.paintLoc();
    });
  };
  InvScreen.prototype.onScan = function (code) {
    var s = this;
    if (!s.invId) { s.msgWarn('Najprv vyberte inventúru.'); return; }
    if (P.get('invMode', 0) === 1) { s.flowScan(code); return; }
    s.post('inv_scan', { inv_id: s.invId, location_id: s.locId, code: code }, function (r) { s.handle(r); });
  };
  InvScreen.prototype.handle = function (r) {
    var s = this;
    if (s.failed(r)) { return; }
    if (r.kind === 'location') {
      s.locId = r.location_id; s.loc = r.loc;
      s.paintLoc();
      beep('ok');
      s.msgClear();
      s.items(r.items);
      return;
    }
    if (r.kind === 'packed') { s.msgOk(r.message); s.items(r.items); return; }
    beep('ok');
    s.lastRecount = !!r.recount;
    s.ask(r.item_id, r.product_id, r.code, r.name, r.unit,
      r.system_qty === null || r.system_qty === undefined ? -1 : r.system_qty,
      r.counted ? r.counted_qty : -1, r.kind === 'extra');
  };
  InvScreen.prototype.items = function (l) {
    var s = this;
    s.out.innerHTML = '';
    l = l || [];
    if (!l.length) { s.out.appendChild(s.empty('Na regáli ' + s.loc + ' podľa systému nič nie je.\nNaskenujte tovar, ktorý tu nájdete.')); return; }
    var done = l.filter(function (x) { return x.counted; }).length;
    s.out.appendChild(s.section('Na regáli: ' + done + ' z ' + l.length + ' spočítaných'));
    l.forEach(function (x) {
      var c = !!x.counted;
      var right = x.recount ? 'prepočítať' : (c ? qty(x.counted_qty) : '—');
      if (!s.blind && !x.recount && x.system_qty !== null && x.system_qty !== undefined) { right += ' / ' + qty(x.system_qty); }
      var card = s.card(x.recount ? 'part' : (c ? 'ok' : ''), function () {
        s.lastRecount = !!x.recount;
        s.ask(x.item_id, 0, x.code, x.name, x.unit, x.system_qty === null || x.system_qty === undefined ? -1 : x.system_qty,
          c ? x.counted_qty : -1, false);
      });
      card.appendChild(s.row([el('div', 't19', x.code), el('div', 't15 mut', x.name)],
        x.recount ? right : right + ' ' + x.unit, 't20' + (x.recount ? ' backc' : (c ? ' okc' : ''))));
      s.out.appendChild(card);
    });
  };
  InvScreen.prototype.ask = function (itemId, productId, code, name, unit, sys, counted, extra) {
    var s = this;
    var info = name + '\nRegál: ' + s.loc;
    if (extra) { info += '\nPodľa systému tu tento tovar nemá byť – zapíše sa ako nález.'; }
    if (this.lastRecount) { info += '\nPrepočítanie rozdielu – spočítajte znova, bez ohľadu na prvý počet.'; }
    if (!s.blind && sys >= 0) { info += '\nPodľa systému: ' + qty(sys) + ' ' + unit; }
    if (counted >= 0) { info += '\nUž zapísané: ' + qty(counted) + ' (prepíše sa)'; }
    qtyDialog(code + ' – koľko je na regáli?', info, counted >= 0 ? counted : 0, 0, null, function (q) {
      if (extra && q <= 0) { s.msgWarn('Pri náleze zadajte množstvo väčšie ako 0.'); return; }
      s.post('inv_count', { inv_id: s.invId, item_id: itemId, product_id: productId, location_id: s.locId, qty: q, token: scanToken() },
        function (r) {
          if (s.failed(r)) { return; }
          s.msgOk(code + ': ' + r.message);
          s.refresh();
        });
    });
  };
  InvScreen.prototype.onResume = function () { if (this.invId > 0 && this.locId > 0) { this.refresh(); } };
  InvScreen.prototype.refresh = function () {
    var s = this;
    if (!s.locId) { return; }
    s.post('inv_scan', { inv_id: s.invId, location_id: s.locId, code: s.loc }, function (r) {
      if (r.ok && r.kind === 'location') { s.items(r.items); }
    });
  };
  InvScreen.prototype.expectKind = function () {
    if (!this.invId) { return 'any'; }
    if (P.get('invMode', 0) === 1) { return this.pProd > 0 ? 'location' : 'product'; }
    return this.locId ? 'product' : 'location';
  };
  InvScreen.prototype.lookupScope = function (q) {
    if (!this.invId) { return; }
    q.ctx = 'inv';
    q.ctx_id = this.invId;
    q.loc_id = P.get('invMode', 0) === 0 ? this.locId : 0;
  };

  /* ---------------- OPRAVA SPOČÍTANÉHO ---------------- */
  function InvCountedScreen(invId, name) {
    Screen.call(this);
    var s = this;
    s.name = 'InvCounted';
    s.invId = invId;
    s.mine = true;
    s.setTitles('Spočítané – oprava', name);
    s.search = el('input', 'sk-field');
    s.search.placeholder = 'Hľadať kód, názov alebo regál';
    s.search.autocomplete = 'off';
    s.search.spellcheck = false;
    var t = null;
    s.search.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { s.load(); }, 350); });
    s.search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); s.load(); } });
    s.mineBtn = s.btn('', 'sec', function () { s.mine = !s.mine; s.load(); });
    s.out = el('div');
    s.out.style.marginTop = '10px';
    add(s.body, s.search, s.mineBtn, s.out);
    s.scan = s.search;
  }
  inherit(InvCountedScreen);
  InvCountedScreen.prototype.hasScan = function () { return true; };
  InvCountedScreen.prototype.onResume = function () { this.load(); };
  InvCountedScreen.prototype.onScan = function (code) { this.search.value = code; this.load(); };
  InvCountedScreen.prototype.deliver = function (code) { this.onScan(code); };
  InvCountedScreen.prototype.load = function () {
    var s = this;
    s.mineBtn.textContent = s.mine ? 'Zobrazené: len moje  ·  ukázať všetky' : 'Zobrazené: všetky  ·  ukázať len moje';
    s.get('inv_counted', { inv_id: s.invId, q: s.search.value.trim(), mine: s.mine ? 1 : 0 }, function (r) {
      s.out.innerHTML = '';
      if (s.failed(r)) { return; }
      var rows = r.rows || [];
      if (!rows.length) { s.out.appendChild(s.empty('Nič spočítané' + (s.mine ? ' vami' : '') + '.')); return; }
      s.out.appendChild(s.section(rows.length + ' záznamov · ťuknutím opravíte'));
      rows.forEach(function (x) {
        var q = qty(x.counted_qty);
        if (x.system_qty !== null && x.system_qty !== undefined) { q += ' / ' + qty(x.system_qty); }
        var card = s.card('', function () { s.edit(x); });
        card.appendChild(s.row([el('div', 't18', x.code + ' · regál ' + x.loc), el('div', 't15 mut', x.name),
          el('div', 't13 mut', (x.who || '') + ' · ' + (x.at || ''))], q + ' ' + x.unit, 't20 okc'));
        s.out.appendChild(card);
      });
    });
  };
  InvCountedScreen.prototype.edit = function (x) {
    var s = this;
    var info = 'Regál: ' + x.loc
      + (x.system_qty === null || x.system_qty === undefined ? '' : '\nPodľa systému: ' + qty(x.system_qty) + ' ' + x.unit)
      + '\nZapísané: ' + qty(x.counted_qty) + ' ' + x.unit + (x.who ? '\nPočítal: ' + x.who : '');
    dialog({
      title: x.code, sub: x.name, info: info,
      actions: [
        ['✎', 'Opraviť množstvo', 'prepíše zapísaný počet', '', function () {
          qtyDialog(x.code + ' – správne množstvo', x.name + '\n' + info, x.counted_qty, 0, null, function (q) {
            s.post('inv_count', { inv_id: s.invId, item_id: x.item_id, qty: q, token: scanToken() }, function (r) {
              if (!s.failed(r)) { s.msgOk(x.code + ' opravené na ' + qty(q)); s.load(); }
            });
          });
        }],
        ['↺', 'Zrušiť spočítanie', 'položka bude znova nespočítaná', 'bad', function () {
          confirmDlg('Zrušiť spočítanie ' + x.code + ' na regáli ' + x.loc + '? Položka bude znova nespočítaná.', 'Zrušiť spočítanie', function () {
            s.post('inv_uncount', { inv_id: s.invId, item_id: x.item_id }, function (r) {
              if (!s.failed(r)) { s.msgOk(r.message); s.load(); }
            });
          });
        }]],
      buttons: [['Zavrieť', null]], single: 'sec'
    });
  };

  /* ---------------- PREPOČÍTANIE ROZDIELOV ---------------- */
  function RecountScreen(invId, name) {
    Screen.call(this);
    var s = this;
    s.name = 'Recount';
    s.invId = invId;
    s.locId = 0;
    s.loc = '';
    s.setTitles('Prepočítanie rozdielov', name);
    s.bar = el('div', 'sk-bar back');
    s.body.appendChild(s.bar);
    s.addScanField(s.body, 'Naskenujte regál alebo tovar');
    s.out = el('div');
    s.body.appendChild(s.out);
    s.bottom.appendChild(s.btn('Všetky regály', 'sec', function () { s.locId = 0; s.loc = ''; s.load(); }));
  }
  inherit(RecountScreen);
  RecountScreen.prototype.onResume = function () { this.load(); };
  RecountScreen.prototype.load = function () {
    var s = this;
    s.bar.textContent = s.locId ? 'Regál ' + s.loc + ' · naskenujte tovar alebo ťuknite naň'
      : 'Naskenujte regál alebo ťuknite na položku';
    s.bar.className = 'sk-bar ' + (s.locId ? 'mark' : 'back');
    s.get('inv_recount', { inv_id: s.invId, location_id: s.locId }, function (r) {
      s.out.innerHTML = '';
      if (s.failed(r)) { return; }
      s.rows = r.rows || [];
      if (!s.rows.length) {
        s.out.appendChild(s.empty(s.locId ? 'Na regáli ' + s.loc + ' nič nečaká na prepočítanie.'
          : 'Všetko je prepočítané (' + (r.done || 0) + ' položiek). Vedúci môže inventúru uzavrieť.'));
        return;
      }
      s.out.appendChild(s.section(s.rows.length + ' čaká · ' + (r.done || 0) + ' prepočítaných'
        + (r.other ? ' · prepočítava iný človek než prvý počet' : '')));
      var lastLoc = null;
      s.rows.forEach(function (x) {
        if (!s.locId && x.loc !== lastLoc) { s.out.appendChild(s.section('Regál ' + (x.loc || '—'))); lastLoc = x.loc; }
        var card = s.card(x.blocked ? '' : 'part', function () { s.ask(x); });
        if (x.blocked) { card.style.opacity = '.55'; }
        card.appendChild(s.row([el('div', 't19', x.code), el('div', 't15 mut', x.name),
          x.blocked ? el('div', 't14 b backc', 'Počítali ste vy – prepočíta iný skladník') : null],
          'prepočítať', 't18 backc'));
        s.out.appendChild(card);
      });
    });
  };
  RecountScreen.prototype.ask = function (x) {
    var s = this;
    if (x.blocked) { s.msgWarn('Tento rozdiel ste počítali vy – prepočítať ho musí iný skladník.'); return; }
    qtyDialog(x.code + ' – koľko je na regáli?', x.name + '\nRegál: ' + (x.loc || '—')
      + '\nPrepočítanie rozdielu – spočítajte znova, bez ohľadu na prvý počet.', 0, 0, null, function (q) {
      s.post('inv_count', { inv_id: s.invId, item_id: x.item_id, qty: q, token: scanToken() }, function (r) {
        if (s.failed(r)) { return; }
        s.msgOk(x.code + ' prepočítané: ' + qty(q) + ' ' + x.unit);
        s.load();
      });
    });
  };
  RecountScreen.prototype.onScan = function (code) {
    var s = this;
    s.post('inv_scan', { inv_id: s.invId, location_id: s.locId, code: code }, function (r) {
      if (s.failed(r)) { return; }
      if (r.kind === 'location') { beep('ok'); s.locId = r.location_id; s.loc = r.loc; s.msgClear(); s.load(); return; }
      var hitRow = null;
      (s.rows || []).forEach(function (x) { if (x.item_id === r.item_id) { hitRow = x; } });
      if (!hitRow) { s.msgWarn(r.code + ' na tomto regáli nečaká na prepočítanie.'); return; }
      beep('ok');
      s.ask(hitRow);
    });
  };
  RecountScreen.prototype.expectKind = function () { return this.locId ? 'product' : 'location'; };
  RecountScreen.prototype.lookupScope = function (q) { q.ctx = 'inv'; q.ctx_id = this.invId; q.loc_id = this.locId; };

  /* ---------------- DIAGNOSTIKA ---------------- */
  function DiagScreen() {
    Screen.call(this);
    var s = this;
    s.name = 'Diag';
    s.setTitles('Diagnostika', 'skúška skenera a spojenia');
    s.body.appendChild(s.section('Spojenie so serverom'));
    s.net = el('div', 't16');
    s.body.appendChild(s.net);
    s.body.appendChild(s.btn('Skúsiť spojenie znova', 'sec small', function () { s.test(); }));
    s.body.appendChild(s.section('Skúška čítačky a kamery'));
    s.body.appendChild(el('div', 't15 mut', 'Naskenujte ľubovoľný kód čítačkou alebo kamerou. Ukáže sa presne to, čo skener prijal.'));
    s.addScanField(s.body, 'Naskenujte skúšobný kód');
    s.got = el('div', 'sk-card');
    s.got.style.cursor = 'default';
    s.got.textContent = 'Zatiaľ nič.';
    s.body.appendChild(s.got);
    s.body.appendChild(s.section('Zariadenie'));
    var dev = el('div', 't15 mut');
    dev.style.whiteSpace = 'pre-line';
    dev.textContent = s.info();
    s.body.appendChild(dev);
    s.bottom.appendChild(s.btn('Nahlásiť problém', '', function () { s.report(); }));
  }
  inherit(DiagScreen);
  DiagScreen.prototype.info = function () {
    return 'Webový skener ' + VERSION + '\n' + navigator.userAgent
      + '\nObrazovka ' + window.innerWidth + '×' + window.innerHeight + ' · hustota ' + (window.devicePixelRatio || 1)
      + '\nČítanie kódov kamerou: ' + ('BarcodeDetector' in window ? 'vstavané v prehliadači (rýchle)' : 'priložená knižnica')
      + '\nKamera: ' + (navigator.mediaDevices && navigator.mediaDevices.getUserMedia ? 'dostupná' : 'nedostupná (treba HTTPS)')
      + '\nSieť: ' + (navigator.onLine ? 'pripojené' : 'bez siete')
      + '\nZáznamov v denníku: ' + LOG.count();
  };
  DiagScreen.prototype.onResume = function () { this.test(); };
  DiagScreen.prototype.test = function () {
    var s = this;
    s.net.textContent = 'Skúšam…';
    var t0 = Date.now();
    request('diag', 'GET', {}).then(function (r) {
      var ms = Date.now() - t0;
      if (!r.ok) {
        s.net.innerHTML = '';
        s.net.appendChild(el('div', 't18 b', '✗ ' + (r.error || 'Server neodpovedá.')));
        s.net.firstChild.style.color = 'var(--bad)';
        return;
      }
      var rights = Object.keys(r.rights || {}).filter(function (k) { return r.rights[k]; });
      s.net.innerHTML = '';
      var ok = el('div', 't18 b okc', '✓ Server odpovedá za ' + ms + ' ms' + (ms > 1500 ? ' – pomalé spojenie' : ''));
      var det = el('div', 't15');
      det.style.whiteSpace = 'pre-line';
      det.textContent = r.system + ' · čas servera ' + r.server_time
        + '\nPrihlásený: ' + r.user + '\nSklad: ' + (r.warehouse || '—')
        + '\nZariadenie: ' + (r.device || 'nezaregistrované') + ' · ' + r.device_id
        + '\nPovolené: ' + (rights.join(', ') || 'nič');
      add(s.net, ok, det);
      if (r.device_error) {
        var de = el('div', 't16 b', '✗ ' + r.device_error);
        de.style.color = 'var(--bad)';
        s.net.appendChild(de);
      }
    });
  };
  DiagScreen.prototype.onScan = function (code) {
    beep('ok');
    var shown = code.replace(/[\x00-\x1f]/g, function (c) { return '<' + c.charCodeAt(0) + '>'; });
    this.got.innerHTML = '';
    add(this.got, el('div', 't22', shown), el('div', 't15 mut', code.length + ' znakov · prijaté ' + new Date().toLocaleTimeString('sk-SK')));
    this.msgOk('Skener funguje – kód prijatý.');
  };
  DiagScreen.prototype.report = function () {
    var s = this;
    var box = el('div');
    box.appendChild(el('div', 'sk-dlg-info', 'Opíšte, čo sa stalo a kedy. K hláseniu sa pripojí denník posledných krokov skenera (bez hesiel).'));
    var ta = el('textarea', 'sk-field');
    ta.style.cssText = 'height:140px;padding:10px 12px;font-family:inherit;font-size:18px;resize:vertical';
    ta.placeholder = 'Napr. pri výdaji PR26-0012 nejde naskenovať regál A-03…';
    box.appendChild(ta);
    var d = dialog({ title: 'Nahlásiť problém', content: box, buttons: [['Zrušiť', null], ['Odoslať', function () {
      var text = ta.value.trim();
      if (!text) { ta.focus(); return; }
      d.close();
      s.post('report', { text: text, info: s.info() + '\nObrazovka pred diagnostikou: ' + (stack.length ? stack[stack.length - 1].name : ''),
        log: LOG.text() }, function (r) {
        if (s.failed(r)) { return; }
        s.msgOk(r.message);
      });
    }, 'keep']] });
    setTimeout(function () { ta.focus(); }, 50);
  };

  /* ---------------- NASTAVENIA ---------------- */
  function SettingsScreen() {
    Screen.call(this);
    var s = this;
    s.name = 'Settings';
    s.setTitles('Nastavenia', 'webový skener ' + VERSION);
    s.body.appendChild(s.btn('Diagnostika a nahlásenie problému', '', function () { push(new DiagScreen()); }));
    if (P.get('token', '')) {
      s.body.appendChild(s.btn('Zmeniť PIN do skenera', 'sec', function () { pinChange(s, '', false, null); }));
    }
    function sw(label, key, def, after) {
      var l = el('label', 'sk-switch');
      var c = el('input');
      c.type = 'checkbox';
      c.checked = P.get(key, def);
      c.onchange = function () { P.set(key, c.checked); if (after) { after(c.checked); } };
      add(l, c, el('span', '', label));
      return l;
    }
    /* ---- spúšť ---- */
    s.body.appendChild(s.section('Spúšť skenera – tlačidlo'));
    var tk = el('div', 't18 b', '');
    function paintK() { tk.textContent = 'Tlačidlo: ' + (P.get('trigKey', '') ? P.get('trigName', P.get('trigKey', '')) : 'nenastavené'); }
    paintK();
    tk.style.padding = '4px 0 8px';
    s.body.appendChild(tk);
    s.body.appendChild(s.btn('Nastaviť tlačidlo', 'sec small', function () {
      var d = dialog({ title: 'Nastaviť spúšť',
        message: 'Stlačte tlačidlo, ktoré má spúšťať skener – napríklad bočné tlačidlo alebo spúšť čítačky (F-klávesy, hlasitosť, ak ju prehliadač posiela).',
        buttons: [['Zrušiť', null]], single: 'sec', onClose: function () { trigCatch = null; } });
      trigCatch = function (e) {
        if (e.key === 'Escape') { d.close(); return; }
        var id = keyId(e);
        if (!id) { return; }
        P.set('trigKey', id);
        P.set('trigName', e.key && e.key.length > 1 ? e.key : (e.code || id));
        trigCatch = null;
        d.close();
        paintK();
        beep('ok');
        toast('Spúšť: ' + P.get('trigName', id));
        Bubble.refresh();
      };
    }));
    s.body.appendChild(s.btn('Zrušiť spúšť', 'sec small', function () {
      P.del('trigKey'); P.del('trigName'); paintK(); Bubble.refresh();
    }));
    s.body.appendChild(el('div', 't16 mut', 'Krátke stlačenie: kamera číta, kým neprečíta kód (najviac 8 s). Podržanie: číta, kým tlačidlo ' +
      'držíte. Ak spúšť čítačky posiela kód sama (režim klávesnice), netreba ju nastavovať. Prehliadač niektoré tlačidlá ' +
      '(napr. hlasitosť na telefóne) nedostane – vtedy použite aplikáciu.'));

    s.body.appendChild(s.section('Kamera'));
    var modes = ['Bublina stále zobrazená, číta stále',
      'Bublina stále zobrazená, číta len po stlačení spúšte',
      'Kamera sa ukáže len po stlačení spúšte',
      'Bublina stále zobrazená, číta len kým držíte spúšť'];
    modes.forEach(function (t, i) {
      var l = el('label', 'sk-switch');
      var r = el('input');
      r.type = 'radio';
      r.name = 'camMode';
      r.checked = P.get('camMode', 0) === i;
      r.onchange = function () {
        P.set('camMode', i);
        if (i !== 2) { P.set('bOn', true); if (bOnSw) { bOnSw.querySelector('input').checked = true; } }
        Bubble.changed();
      };
      add(l, r, el('span', '', t));
      s.body.appendChild(l);
    });
    s.body.appendChild(el('div', 't16 mut', 'Bez nastaveného tlačidla slúži ako spúšť ťuknutie do kamery (pri „kým držíte“ prst na kamere) ' +
      'alebo tlačidlo s fotoaparátom vedľa poľa na sken. „Len po stlačení“ zabráni, aby kamera prečítala susedný kód.'));
    var bOnSw = sw('Kamera v bubline na obrazovkách so skenovaním', 'bOn', false);
    s.body.appendChild(bOnSw);
    var al = el('div', 't18', '');
    var rg = el('input', 'sk-range');
    rg.type = 'range'; rg.min = 0; rg.max = 70; rg.step = 5;
    rg.value = 100 - P.get('bAlpha', 100);
    function paintA() { al.textContent = 'Priehľadnosť kamery: ' + rg.value + ' %'; }
    rg.oninput = function () { paintA(); P.set('bAlpha', 100 - Number(rg.value)); Bubble.refresh(); };
    paintA();
    al.style.paddingTop = '10px';
    add(s.body, al, rg);
    var rs = s.btn('Vrátiť bublinu na pôvodné miesto', 'sec small', function () {
      ['bX', 'bY', 'bW', 'bH', 'mX', 'mY'].forEach(function (k) { P.del(k); });
      Bubble.refresh();
      toast('Bublina je späť na pôvodnom mieste.');
    });
    s.body.appendChild(rs);
    s.body.appendChild(s.section('Zvuky a vibrácie'));
    s.body.appendChild(sw('Zvuky', 'sndOn', true));
    var vl = el('div', 't18', '');
    var vr = el('input', 'sk-range');
    vr.type = 'range'; vr.min = 10; vr.max = 100; vr.step = 5;
    vr.value = P.get('sndVol', 90);
    function paintV() { vl.textContent = 'Hlasitosť: ' + vr.value + ' %'; }
    vr.oninput = paintV;
    vr.onchange = function () { P.set('sndVol', Number(vr.value)); beep('ok'); };
    paintV();
    vl.style.paddingTop = '10px';
    add(s.body, vl, vr);
    s.body.appendChild(sw('Vibrácie', 'vibOn', true));
    s.body.appendChild(sw('Klik pri stlačení spúšte', 'trigClick', true));
    s.body.appendChild(s.btn('Vyskúšať zvuky (OK · upozornenie · chyba)', 'sec small', function () {
      beep('ok');
      setTimeout(function () { beep('warn'); }, 700);
      setTimeout(function () { beep('err'); }, 1400);
    }));
    s.body.appendChild(el('div', 't16 mut', 'Zvuk ide cez hlasitosť médií zariadenia – keď je stlmená, skener je tichý.'));
    s.body.appendChild(s.section('Obrazovka'));
    s.body.appendChild(sw('Celá obrazovka (na telefóne, na výšku)', 'full', true, function (v) {
      if (!v && document.fullscreenElement) { document.exitFullscreen().catch(function () { /* nič */ }); }
    }));
    s.body.appendChild(sw('Obrazovka nezhasína počas práce', 'keep', true, function (v) {
      if (!v && lock) { lock.release(); lock = null; } else { wake(); }
    }));
    s.body.appendChild(s.section('Čítačka'));
    s.body.appendChild(el('div', 't16 mut',
      'Čítačku nastavte do režimu klávesnice s Enterom na konci. Kód napíše do poľa na sken a odošle sám. ' +
      'Číslami 1–9 sa v menu vyberá dlaždica.'));
    s.body.appendChild(s.section('Aplikácia pre Android'));
    var apk = el('div', 't16 mut', 'Načítava sa…');
    s.body.appendChild(apk);
    fetch('app.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (a) {
      apk.innerHTML = '';
      if (a && a.url) {
        apk.appendChild(document.createTextNode('Rovnaký skener ako aplikácia (verzia ' + (a.version || '') + ') – s čítačkou cez systém a automatickou aktualizáciou. '));
        var link = el('a', 'sk-link', 'Stiahnuť APK');
        link.href = a.url;
        apk.appendChild(link);
      } else {
        apk.textContent = 'Aplikácia zatiaľ nie je zverejnená.';
      }
    }).catch(function () { apk.textContent = 'Informácie o aplikácii sa nepodarilo načítať.'; });
    s.body.appendChild(s.section('Iné'));
    var cl = el('a', 'sk-link', 'Klasický webový terminál');
    cl.href = 'index.php?p=menu';
    var sys = el('a', 'sk-link', 'Otvoriť systém ' + brandName());
    sys.href = '../index.php';
    var box = el('div', 't16');
    box.style.cssText = 'display:flex;flex-direction:column;gap:14px;padding:6px 0 10px';
    add(box, cl, sys);
    s.body.appendChild(box);
  }
  inherit(SettingsScreen);

  /* ------------------------------------------------------------------
     ŠTART
     ------------------------------------------------------------------ */
  try { history.replaceState({ sk: 'base' }, ''); history.pushState({ sk: 'root' }, ''); } catch (e) { /* nič */ }
  if (P.get('token', '')) {
    setScreen(new MenuScreen(), true);
  } else {
    setScreen(new LoginScreen(), true);
  }
  /* Znamenie „skener je otvorený" každých 5 sekúnd: drží miesto v licencii a zároveň
     sa skener hneď dozvie, že ho správca odhlásil. Zatvorenie stránky miesto uvoľní. */
  var beating = false, leaving = false;      // pri zatváraní príde aj „na pozadí“ – to už neposielať
  function beat() {
    var tok = P.get('token', '');
    if (!tok || beating) { return; }
    beating = true;
    request('ping', 'GET', {}).then(function (r) {
      beating = false;
      if (!r.ok && r.code === 'auth' && P.get('token', '') === tok) { loggedOut(r.error); }
    });
  }
  function isHidden() { return document.visibilityState === 'hidden'; }
  setInterval(function () { if (!isHidden()) { beat(); } }, 5000);
  document.addEventListener('visibilitychange', function () {
    if (leaving || !P.get('token', '')) { return; }
    if (isHidden()) { request('hide', 'GET', {}); } else { beat(); }
  });
  var tabs = null;
  try { tabs = new window.BroadcastChannel('wms-skener'); tabs.onmessage = function () { setTimeout(beat, 1500); }; } catch (e) { /* starší prehliadač */ }
  window.addEventListener('pagehide', function () {
    leaving = true;
    if (P.get('token', '')) { request('leave', 'GET', {}); if (tabs) { tabs.postMessage('bye'); } }
  });
  window.addEventListener('pageshow', function (e) { leaving = false; if (e.persisted) { beat(); } });
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(function () { /* bez offline vzhľadu */ });
  }
})();
