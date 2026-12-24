/* =====================================================================
   Servisný pracovník terminálu.

   Cieľom NIE JE plná práca offline – doklady a zásoby musia byť vždy
   čerstvé, inak by skladník pracoval so starými číslami. Ukladá sa preto
   len statický vzhľad (CSS, JS, ikony), aby sa aplikácia spustila okamžite
   aj pri slabom signáli. Samotné stránky idú vždy zo servera; keď server
   nie je dostupný, zobrazí sa zrozumiteľná offline stránka.

   Skeny vzniknuté počas výpadku drží fronta v scan.js (localStorage)
   a odošlú sa po obnovení spojenia.
   ===================================================================== */
const CACHE = 'rga-wms-terminal-v3';
const SHELL = [
  'assets/scan.css',
  'assets/scan.js',
  'assets/skener.css',
  'assets/skener.js',
  'assets/icon-192.png',
  'assets/icon-512.png',
  'manifest.webmanifest'
];

self.addEventListener('install', (e) => {
  e.waitUntil(
    caches.open(CACHE)
      .then((c) => c.addAll(SHELL))
      .then(() => self.skipWaiting())
      .catch(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;                 /* zápisy nikdy z cache */

  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (/\/(api|app)\.php$/.test(url.pathname)) return;   /* údaje vždy priamo zo servera */

  const isAsset = /\.(css|js|png|webmanifest)$/.test(url.pathname);

  if (isAsset) {
    /* vzhľad: najprv cache, na pozadí sa obnoví */
    e.respondWith(
      caches.match(req).then((hit) => {
        const net = fetch(req).then((res) => {
          if (res && res.ok) {
            const copy = res.clone();
            caches.open(CACHE).then((c) => c.put(req, copy));
          }
          return res;
        }).catch(() => hit);
        return hit || net;
      })
    );
    return;
  }

  /* stránky: vždy zo siete, pri výpadku zrozumiteľná hláška */
  e.respondWith(
    fetch(req).catch(() => new Response(
      `<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8">
       <meta name="viewport" content="width=device-width,initial-scale=1">
       <title>Bez spojenia</title>
       <link href="assets/scan.css" rel="stylesheet"></head><body>
       <header class="sc-head"><div class="t">Bez spojenia</div></header>
       <main class="sc-main">
         <div class="sc-flash sc-warn">Server nie je dostupný.</div>
         <div class="sc-empty">Skontrolujte pripojenie k sieti.<br>
           Naskenované položky sa uložili a odošlú sa po obnovení spojenia.</div>
         <div class="sc-bar">
           <a class="sc-btn third" style="margin-left:auto"
              href="javascript:location.reload()">Skúsiť znova</a>
         </div>
       </main></body></html>`,
      { headers: { 'Content-Type': 'text/html; charset=utf-8' }, status: 503 }
    ))
  );
});
