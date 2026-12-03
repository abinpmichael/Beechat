/*
 * BeeChat Admin service worker.
 *
 * What it does: lets the dashboard install as a phone/desktop app and shows the
 * last-loaded app screen if the network drops.
 *
 * What it never does: cache or touch API calls (/server/*), login data, uploads,
 * the chat widget (/widget, widget.js) or anything from another site. Those
 * requests go straight to the network exactly as before.
 */
const CACHE = 'beechat-shell-v1';
const SHELL_URL = '/dashboard';
const PRECACHE = ['/manifest.webmanifest', '/icons/icon-192.png', '/icons/icon-512.png'];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith('beechat-') && k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

// Pages that belong to the installed app. Everything else (landing page, blog,
// widget, ticket tracking) is left alone.
const isAppPage = (path) =>
  path === '/dashboard' || path.startsWith('/dashboard/') || path === '/login' || path === '/register';

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.startsWith('/server/')) return; // API + uploads: never cached

  // App pages: always try the network first (so deploys show up at once);
  // keep one copy of the page shell for when the phone is offline.
  if (req.mode === 'navigate') {
    if (!isAppPage(url.pathname)) return;
    event.respondWith(
      fetch(req)
        .then((res) => {
          if (res.ok && res.type === 'basic') {
            const copy = res.clone();
            caches.open(CACHE).then((c) => c.put(SHELL_URL, copy));
          }
          return res;
        })
        .catch(() => caches.match(SHELL_URL).then((r) => r || Response.error()))
    );
    return;
  }

  // Built JS/CSS files have a hash in their name, so a cached copy never goes stale.
  // Only for requests made by the dashboard screens (the page that asked is in
  // the referrer); the widget and public pages are not touched at all.
  if (url.pathname.startsWith('/assets/') || url.pathname.startsWith('/icons/')) {
    let from = '';
    try { from = new URL(req.referrer).pathname; } catch { return; }
    if (!isAppPage(from)) return;
    event.respondWith(
      caches.match(req).then((hit) => hit || fetch(req).then((res) => {
        if (res.ok && res.type === 'basic') {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(req, copy));
        }
        return res;
      }))
    );
  }
});
