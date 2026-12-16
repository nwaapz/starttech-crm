const CACHE = 'exhibition-survey-v9';
const SHELL = ['./', './index.html', './app.css?v=9', './app.js?v=9', './manifest.webmanifest', './icon.svg', './icon-192.png', './icon-512.png'];
self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(SHELL)));
  self.skipWaiting();
});
self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key !== CACHE).map(key => caches.delete(key)))));
  self.clients.claim();
});
self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET' || new URL(event.request.url).pathname.includes('/api/')) return;
  event.respondWith(fetch(event.request).then(response => {
    if (response.ok) {
      const cachedResponse = response.clone();
      caches.open(CACHE).then(cache => cache.put(event.request, cachedResponse)).catch(() => {});
    }
    return response;
  }).catch(() => caches.match(event.request)));
});
