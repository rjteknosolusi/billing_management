```js
/**
 * =====================================================
 * LIBRAA HOME ISP - SERVICE WORKER
 * =====================================================
 * Optimized for:
 * - PHP Session Login
 * - Admin / Portal / Sales / Technician Auth
 * - PWA Install
 * - Static Asset Cache
 * - Safe Dynamic Request Handling
 * =====================================================
 */

const STATIC_CACHE = 'gembok-static-v6';
const DYNAMIC_CACHE = 'gembok-dynamic-v6';

/**
 * Files cached during installation
 */
const STATIC_FILES = [
    '/',
    '/index.php',
    '/manifest.json',

    // Icons
    '/assets/icons/icon-192x192.png?v=2',
    '/assets/icons/icon-512x512.png?v=2'
];

/**
 * ==========================================
 * INSTALL
 * ==========================================
 */
self.addEventListener('install', (event) => {
    self.skipWaiting();

    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => {
                return cache.addAll(STATIC_FILES);
            })
            .catch((error) => {
                console.error('Service Worker install error:', error);
            })
    );
});

/**
 * ==========================================
 * ACTIVATE
 * ==========================================
 */
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((cacheNames) => {
            return Promise.all(
                cacheNames.map((cacheName) => {
                    const allowedCaches = [
                        STATIC_CACHE,
                        DYNAMIC_CACHE
                    ];

                    if (!allowedCaches.includes(cacheName)) {
                        return caches.delete(cacheName);
                    }
                })
            );
        })
    );

    self.clients.claim();
});

/**
 * ==========================================
 * FETCH
 * ==========================================
 */
self.addEventListener('fetch', (event) => {

    const request = event.request;
    const url = new URL(request.url);

    /**
     * ------------------------------------------
     * 1. ONLY CACHE GET REQUESTS
     * ------------------------------------------
     * Prevent POST login/session/csrf issues
     */
    if (request.method !== 'GET') {
        return;
    }

    /**
     * ------------------------------------------
     * 2. SAME ORIGIN ONLY
     * ------------------------------------------
     * Ignore CDN / external domains
     */
    if (url.origin !== self.location.origin) {
        return;
    }

    /**
     * ------------------------------------------
     * 3. BYPASS AUTH / SESSION PAGES
     * ------------------------------------------
     * Never cache login/dashboard session pages
     */
    const excludedPaths = [
        '/admin/',
        '/portal/',
        '/sales/',
        '/technician/',
        '/logout.php',
        '/login.php'
    ];

    const shouldBypass = excludedPaths.some((path) =>
        url.pathname.startsWith(path)
    );

    if (shouldBypass) {
        event.respondWith(
            fetch(request, {
                cache: 'no-store'
            })
        );

        return;
    }

    /**
     * ------------------------------------------
     * 4. STATIC ASSETS
     * ------------------------------------------
     * Cache First Strategy
     */
    const isStaticAsset =
        request.destination === 'style' ||
        request.destination === 'script' ||
        request.destination === 'image' ||
        request.destination === 'font' ||
        request.destination === 'manifest';

    if (isStaticAsset) {
        event.respondWith(
            caches.match(request).then((cachedResponse) => {

                if (cachedResponse) {
                    return cachedResponse;
                }

                return fetch(request)
                    .then((networkResponse) => {

                        if (
                            !networkResponse ||
                            networkResponse.status !== 200 ||
                            networkResponse.redirected
                        ) {
                            return networkResponse;
                        }

                        const responseClone =
                            networkResponse.clone();

                        caches.open(STATIC_CACHE)
                            .then((cache) => {
                                cache.put(
                                    request,
                                    responseClone
                                );
                            });

                        return networkResponse;
                    })
                    .catch(() => {
                        return caches.match(request);
                    });
            })
        );

        return;
    }

    /**
     * ------------------------------------------
     * 5. HTML / PAGE REQUESTS
     * ------------------------------------------
     * Network First Strategy
     * Safe for PHP Dynamic Content
     */
    if (request.mode === 'navigate') {

        event.respondWith(
            fetch(request)
                .then((networkResponse) => {

                    if (
                        !networkResponse ||
                        networkResponse.status !== 200 ||
                        networkResponse.redirected
                    ) {
                        return networkResponse;
                    }

                    const responseClone =
                        networkResponse.clone();

                    caches.open(DYNAMIC_CACHE)
                        .then((cache) => {
                            cache.put(
                                request,
                                responseClone
                            );
                        });

                    return networkResponse;
                })
                .catch(async () => {

                    const cachedResponse =
                        await caches.match(request);

                    if (cachedResponse) {
                        return cachedResponse;
                    }

                    return caches.match('/index.php');
                })
        );

        return;
    }

    /**
     * ------------------------------------------
     * 6. OTHER REQUESTS
     * ------------------------------------------
     * Network First
     */
    event.respondWith(
        fetch(request)
            .then((networkResponse) => {
                return networkResponse;
            })
            .catch(() => {
                return caches.match(request);
            })
    );
});
```
