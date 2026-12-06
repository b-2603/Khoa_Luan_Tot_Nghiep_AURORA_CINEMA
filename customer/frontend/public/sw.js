// Aurora Cinema Customer PWA Service Worker (Network-first, never blocks live APIs)
const CACHE_NAME = 'aurora-cinema-pwa-v3';

self.addEventListener('install', (event) => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) =>
      cache.addAll(['/manifest.webmanifest?v=5star2', '/icons/icon-192.png?v=5star2', '/icons/icon-512.png?v=5star2']).catch(() => {})
    )
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);
  // Never intercept backend APIs, payments, or other portals (/pos, /tms, /ems)
  if (
    url.origin !== self.location.origin ||
    url.pathname.includes('/backend/') ||
    url.pathname.endsWith('.php') ||
    url.pathname.startsWith('/pos') ||
    url.pathname.startsWith('/tms') ||
    url.pathname.startsWith('/ems')
  ) {
    return;
  }

  // Network-first so every cPanel update appears immediately
  event.respondWith(
    fetch(req)
      .then((res) => {
        if (res && res.status === 200 && res.type === 'basic') {
          const clone = res.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(req, clone)).catch(() => {});
        }
        return res;
      })
      .catch(() => caches.match(req))
  );
});

