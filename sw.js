// Minimal xidmət işçisi: tətbiq kimi quraşdırıla bilsin. Heç nə keşlənmir (məlumat həmişə canlıdır).
self.addEventListener('install', e => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', e => {
  if (e.request.mode === 'navigate') {
    e.respondWith(fetch(e.request).catch(() => new Response('<meta charset="utf-8"><meta name="viewport" content="width=device-width"><body style="font:16px system-ui;padding:32px;text-align:center"><h3>İnternet yoxdur</h3><p>Bağlantı bərpa olunanda səhifəni yeniləyin.</p>', {headers: {'Content-Type': 'text/html; charset=utf-8'}})));
  }
});
