/*
  Nachal service worker: keeps the app itself and member photos available offline.
  The member data lives in IndexedDB (see resources/js/db.js), not here.

  The page registers /sw.js?v=<build hash>. A new build changes the hash, so
  phones install the new version and drop the old files.

  An update reaches a phone in two openings. The first, with internet, still shows
  the saved version and fetches the new page in the background; the next shows the
  new page. The new page is saved only once every file it needs is saved too, so
  the next opening works even without internet. (Saving the page alone used to open
  to a blank screen offline.)
*/
const VERSION = new URL(self.location.href).searchParams.get('v') || 'dev';
const SHELL_CACHE = `nachal-shell-${VERSION}`;
const PHOTO_CACHE = 'nachal-photos';
const STATIC_FILES = [
    '/',
    '/manifest.json',
    '/favicon.png',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/icons/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        (async () => {
            const cache = await caches.open(SHELL_CACHE);
            const files = await buildFiles();
            await cache.addAll([...STATIC_FILES, ...files].map((url) => new Request(url, { cache: 'reload' })));
            await self.skipWaiting();
        })(),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            for (const key of await caches.keys()) {
                if (key.startsWith('nachal-shell-') && key !== SHELL_CACHE) await caches.delete(key);
            }
            await self.clients.claim();
        })(),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (request.mode === 'navigate' && !url.pathname.startsWith('/api/') && url.pathname !== '/up') {
        event.respondWith(appShell(event));
        return;
    }
    if (/^\/api\/members\/[^/]+\/photo$/.test(url.pathname)) {
        event.respondWith(photo(request, url));
        return;
    }
    if (url.pathname.startsWith('/api/')) {
        return; // Always live. The app keeps its own copy of the data.
    }
    event.respondWith(cacheFirst(request, url));
});

/**
 * Every screen is the same page (Vue picks the screen), so serve the saved copy
 * at once and refresh it in the background for next time.
 */
async function appShell(event) {
    const cache = await caches.open(SHELL_CACHE);
    const cached = await cache.match('/');
    const fresh = fetch('/', { cache: 'no-store', credentials: 'same-origin' });
    const saved = fresh.then((response) => (response.ok ? keepPage(cache, response.clone()) : null)).catch(() => {});

    if (cached) {
        event.waitUntil(saved);
        return cached;
    }
    try {
        const response = await fresh;
        event.waitUntil(saved);
        return response;
    } catch {
        return new Response('Nachal needs an internet connection the first time it opens on this device.', {
            status: 503,
            headers: { 'Content-Type': 'text/plain; charset=utf-8' },
        });
    }
}

/**
 * Saves a fresh copy of the page, but only once every file it asks for is saved too.
 * After an update those are the new version's files: all of them are saved first,
 * screens that load later included. If that fails, the old page and files stay.
 */
async function keepPage(cache, response) {
    const needs = filesIn(await response.clone().text());
    if (!(await allSaved(needs))) {
        const files = await buildFiles();
        const missing = [];
        for (const url of files) if (!(await caches.match(url))) missing.push(url);
        await cache.addAll(missing);
        // A page and files from two different updates (one was published mid-way): try next time.
        if (!(await allSaved(needs))) return;
    }
    await cache.put('/', response);
}

/** The app's own files that a page asks for: its scripts, styles and fonts. */
function filesIn(page) {
    const files = new Set();
    for (const [, address] of page.matchAll(/(?:src|href)="([^"]+)"/g)) {
        const url = new URL(address, self.location.origin);
        if (url.origin === self.location.origin && url.pathname.startsWith('/build/')) files.add(url.pathname);
    }
    return [...files];
}

async function allSaved(urls) {
    for (const url of urls) if (!(await caches.match(url))) return false;
    return true;
}

/** Every file of the version on the server, from the list the build writes. */
async function buildFiles() {
    const manifest = await (await fetch('/build/manifest.json', { cache: 'no-store' })).json();
    const files = new Set();
    for (const chunk of Object.values(manifest)) {
        files.add(`/build/${chunk.file}`);
        for (const file of chunk.css ?? []) files.add(`/build/${file}`);
        for (const file of chunk.assets ?? []) files.add(`/build/${file}`);
    }
    return [...files];
}

/** Photo URLs change when the photo does, so a saved copy never goes stale. */
async function photo(request, url) {
    const cache = await caches.open(PHOTO_CACHE);
    const cached = await cache.match(request);
    if (cached) return cached;

    const response = await fetch(request);
    if (response.ok) {
        await cache.put(request, response.clone());
        // Drop older versions of this person's photo.
        for (const old of await cache.keys()) {
            const oldUrl = new URL(old.url);
            if (oldUrl.pathname === url.pathname && oldUrl.search !== url.search) await cache.delete(old);
        }
    }
    return response;
}

async function cacheFirst(request, url) {
    const cached = await caches.match(request);
    if (cached) return cached;

    const response = await fetch(request);
    if (response.ok && url.pathname.startsWith('/build/')) {
        const cache = await caches.open(SHELL_CACHE);
        await cache.put(request, response.clone());
    }
    return response;
}
