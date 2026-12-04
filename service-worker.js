const CACHE_NAME = 'fama-cbt-shell-v3';
const SHELL_FILES = [
  './offline.html',
  './assets/css/style.css',
  './assets/pwa/icon-192.png',
  './assets/pwa/icon-512.png'
];

self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE_NAME).then(cache => cache.addAll(SHELL_FILES)));
});

self.addEventListener('message', event => {
  if (event.data && event.data.type === 'FAMA_SKIP_WAITING') self.skipWaiting();
});

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter(key => key.startsWith('fama-cbt-shell-') && key !== CACHE_NAME).map(key => caches.delete(key)));
    await self.clients.claim();
  })());
});

// Never cache authenticated HTML, questions, answers, or results. Cache only
// the app shell and static assets; online exam data always comes from the site.
self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET' || new URL(request.url).origin !== self.location.origin) return;
  const url = new URL(request.url);
  if (url.pathname.endsWith('/offline.html') || /\.(?:css|js|png|svg|woff2?)$/i.test(url.pathname)) {
    event.respondWith((async () => {
      const cached = await caches.match(request);
      if (cached) return cached;
      const response = await fetch(request);
      if (response.ok) {
        const cache = await caches.open(CACHE_NAME);
        cache.put(request, response.clone());
      }
      return response;
    })());
    return;
  }
  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(async () => (await caches.match(new URL('./offline.html', self.registration.scope))) || Response.error()));
  }
});

self.addEventListener('push', event => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (_) { data = { body: event.data ? event.data.text() : '' }; }
  const notification = {
    body: data.body || 'You have an update in the FAMA CBT portal.',
    icon: new URL('./assets/pwa/icon-192.png', self.registration.scope).href,
    badge: new URL('./assets/pwa/icon-192.png', self.registration.scope).href,
    tag: data.tag || (data.id ? 'fama-notice-' + data.id : 'fama-notice'),
    renotify: false,
    data: { id: data.id || null, url: data.url || './student/dashboard.php' }
  };
  event.waitUntil((async () => {
    const openClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const focusedClient = openClients.find(client => client.focused && new URL(client.url).origin === self.location.origin);
    if (focusedClient) {
      focusedClient.postMessage({ type: 'FAMA_PUSH_NOTIFICATION', notification: data });
      return;
    }
    await self.registration.showNotification(data.title || 'FAMA CBT update', notification);
  })());
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const target = new URL(event.notification.data?.url || './student/dashboard.php', self.registration.scope).href;
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of windows) {
      if (new URL(client.url).origin === self.location.origin && 'focus' in client) {
        if ('navigate' in client) await client.navigate(target);
        return client.focus();
      }
    }
    return self.clients.openWindow(target);
  })());
});
