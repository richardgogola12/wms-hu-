/* Znamenie „stránka je otvorená" – drží miesto v licencii.
     otvorená stránka     každých data-every sekúnd,
     stránka na pozadí    raz oznámi, že je na pozadí (prehliadač časovače brzdí),
     zatvorenie stránky   miesto sa uvoľní do pár sekúnd.
   Keď správca používateľa odhlási, server odpovie presmerovaním na prihlásenie
   a stránka tam prejde hneď – nečaká na ďalšie kliknutie.
   data-watch: stránka so zoznamom prihlásených sa po zmene sama obnoví. */
(function () {
  if (window.hxPing) { return; }
  var me = document.currentScript, URL0 = me.dataset.ping, every = Number(me.dataset.every || 15) * 1000;
  var busy = false, leaving = false;      // pri zatváraní príde aj „na pozadí“ – to už neposielať
  function send(state, last) {
    if (busy && !last) { return; }
    busy = true;
    fetch(URL0 + (state ? '&s=' + state : ''), { credentials: 'same-origin', cache: 'no-store', redirect: 'manual', keepalive: !!last })
      .then(function (r) {
        busy = false;
        if (r.type === 'opaqueredirect' && !last) { clearInterval(window.hxPing); location.href = 'login.php'; }
      }).catch(function () { busy = false; });
  }
  var hidden = function () { return document.visibilityState === 'hidden'; };
  window.hxPing = setInterval(function () { send(hidden() ? 'hide' : ''); }, every);
  document.addEventListener('visibilitychange', function () { if (!leaving) { send(hidden() ? 'hide' : '', hidden()); } });
  window.addEventListener('pageshow', function () { leaving = false; send(''); });

  /* druhá otvorená karta sa po zatvorení prvej hneď ozve, aby miesto ostalo obsadené */
  var ch = null;
  try { ch = new window.BroadcastChannel('wms-presence'); } catch (e) { /* starší prehliadač */ }
  if (ch) { ch.onmessage = function () { setTimeout(function () { send(hidden() ? 'hide' : ''); }, 1500); }; }
  window.addEventListener('pagehide', function () { leaving = true; send('leave', true); if (ch) { ch.postMessage('bye'); } });

  if (me.dataset.watch) {
    var sig = null, dirty = false;
    document.addEventListener('input', function () { dirty = true; });
    setInterval(function () {
      if (hidden() || dirty) { return; }
      fetch(me.dataset.watch, { credentials: 'same-origin', cache: 'no-store', redirect: 'manual' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d || !d.sig) { return; }
          if (sig !== null && d.sig !== sig && !dirty) { location.replace(location.href.split('#')[0]); return; }
          sig = d.sig;
        }).catch(function () { /* skúsi sa znova */ });
    }, 3000);
  }
}());
