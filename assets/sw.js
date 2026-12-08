/* Loan Bridge — Service Worker
   Assets cached forever (versioned URLs).  Pages: network-first, offline fallback. */
var CACHE = 'lb-v1';

self.addEventListener('install', function () { self.skipWaiting(); });

self.addEventListener('activate', function (e) {
  e.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') return;
  var url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  /* Static assets — cache-first (URLs are versioned, so cache is always fresh) */
  if (url.pathname.startsWith('/assets/')) {
    e.respondWith(
      caches.match(req).then(function (cached) {
        if (cached) return cached;
        return fetch(req).then(function (res) {
          if (res.ok) { var c = res.clone(); caches.open(CACHE).then(function (s) { s.put(req, c); }); }
          return res;
        });
      })
    );
    return;
  }

  /* PHP pages — network-first (financial data must always be fresh), offline fallback */
  e.respondWith(
    fetch(req).catch(function () {
      return caches.match(req).then(function (cached) {
        return cached || offlinePage();
      });
    })
  );
});

function offlinePage() {
  return new Response(
    '<!doctype html><html lang="en"><head>'
    + '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
    + '<title>Offline · Loan Bridge</title>'
    + '<style>'
    + '*{box-sizing:border-box}'
    + 'body{font-family:system-ui,-apple-system,sans-serif;margin:0;min-height:100svh;display:flex;align-items:center;justify-content:center;background:#f4f6fa;color:#1e293b;padding:1rem}'
    + '.c{background:#fff;border-radius:16px;padding:2.5rem 2rem;text-align:center;max-width:380px;width:100%;box-shadow:0 4px 24px rgba(0,0,0,.08)}'
    + '.ico{margin-bottom:1.2rem;opacity:.35}'
    + 'h1{font-size:1.3rem;font-weight:700;margin:0 0 .4rem}'
    + 'p{color:#64748b;margin:.35rem 0;font-size:.95rem}'
    + 'button{margin-top:1.5rem;padding:.75rem 2rem;background:#0f766e;color:#fff;border:0;border-radius:8px;font:600 1rem system-ui,-apple-system,sans-serif;cursor:pointer;width:100%;transition:background .15s}'
    + 'button:hover{background:#0d6460}'
    + '</style>'
    + '</head><body><div class="c">'
    + '<svg class="ico" width="52" height="52" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">'
    + '<line x1="1" y1="1" x2="23" y2="23"/>'
    + '<path d="M16.72 11.06A10.94 10.94 0 0 1 19 12.55"/><path d="M5 12.55a10.94 10.94 0 0 1 5.17-2.39"/>'
    + '<path d="M10.71 5.05A16 16 0 0 1 22.56 9"/><path d="M1.42 9a15.91 15.91 0 0 1 4.7-2.88"/>'
    + '<path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/>'
    + '</svg>'
    + '<h1>You’re offline</h1>'
    + '<p>Loan Bridge can’t reach the server.</p>'
    + '<p>Check your internet connection and try again.</p>'
    + '<button onclick="location.reload()">Try again</button>'
    + '</div></body></html>',
    { headers: { 'Content-Type': 'text/html; charset=utf-8' } }
  );
}
