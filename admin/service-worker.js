const CACHE_NAME = 'fennetech-menu-v5';
const LOCAL_ASSETS_TO_CACHE = [
  'admin.php',
  'stats.php',
  'settings.php',
  'subscription.php',
  '../assets/css/admin.css'
];
const EXTERNAL_ASSETS_TO_CACHE = [
  'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css',
  'https://cdn.jsdelivr.net/npm/chart.js'
];

// 1. Installation : mise en cache des fichiers locaux + externes tolérants
self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(async (cache) => {
      await cache.addAll(LOCAL_ASSETS_TO_CACHE);

      await Promise.all(
        EXTERNAL_ASSETS_TO_CACHE.map(async (url) => {
          try {
            const req = new Request(url, { mode: 'no-cors' });
            const res = await fetch(req);
            await cache.put(req, res);
          } catch (err) {
            // Ignore l'échec d'une ressource externe sans bloquer l'installation du SW
          }
        })
      );
    })
  );
  self.skipWaiting();
});

// 2. Activation : nettoyage des anciens caches + prise de contrôle immédiate
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((cacheNames) => {
      return Promise.all(
        cacheNames.map((cacheName) => {
          if (cacheName !== CACHE_NAME) {
            return caches.delete(cacheName);
          }
        })
      );
    }).then(() => self.clients.claim())
  );
});

// 3. Interception des requêtes
self.addEventListener('fetch', (event) => {
  if (event.request.method !== 'GET') return;
  if (event.request.url.includes('/actions/') || event.request.url.includes('supabase')) return;

  const url = new URL(event.request.url);
  if (url.origin !== self.location.origin) return;

  event.respondWith(
    caches.match(event.request).then((response) => {
      return response || fetch(event.request);
    })
  );
});