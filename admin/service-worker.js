const CACHE_NAME = 'fennetech-menu-v5';
const ASSETS_TO_CACHE = [
  'admin.php',
  'stats.php',
  'settings.php',
  'subscription.php',
  '../assets/css/admin.css',
  'https://cdn.tailwindcss.com',
  'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css',
  'https://cdn.jsdelivr.net/npm/chart.js'
];

// 1. Installation : on met les fichiers en cache
self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS_TO_CACHE);
    })
  );
  self.skipWaiting();
});

// 2. Activation : on nettoie les anciens caches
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
    })
  );
});

// 3. Interception des requêtes
self.addEventListener('fetch', (event) => {
  // On ne met pas en cache les requêtes POST (modifications de prix, AJAX)
  if (event.request.method !== 'GET') return;
  
  // On ne met pas en cache les requêtes vers Supabase ou les actions PHP
  if (event.request.url.includes('/actions/') || event.request.url.includes('supabase')) return;

  const url = new URL(event.request.url);
  const isPage = event.request.mode === 'navigate' || url.pathname.endsWith('.php');
  if (isPage) {
    // Pages HTML : réseau d'abord (jamais de menu/prix perime depuis le cache), cache en secours hors-ligne
    event.respondWith(
      fetch(event.request).then((response) => {
        if (response.ok) {
          const copy = response.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(event.request, copy));
        }
        return response;
      }).catch(() => caches.match(event.request))
    );
    return;
  }

  // Assets statiques (CSS, JS, images, polices) : cache d'abord
  event.respondWith(
    caches.match(event.request).then((response) => {
      return response || fetch(event.request);
    })
  );
});