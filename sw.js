'use strict';

var CACHE_NAME = 'registro-venta-v11';
var OUTBOX_DATABASE = 'registro-venta-offline';
var OUTBOX_STORE = 'outbox';
var PRECACHE_URLS = [
    './style.css',
    './app.js?v=10',
    './manifest.webmanifest',
    './icons/icon-180.png',
    './icons/icon-192.png',
    './icons/icon-512.png'
];
var APP_SHELL_URL = './index.php';

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(function (cache) {
                return cache.addAll(PRECACHE_URLS).then(function () {
                    var appShellUrl = new URL(APP_SHELL_URL, self.registration.scope).href;
                    return fetch(appShellUrl).then(function (response) {
                        if (response.ok && response.headers.get('X-Offline-Do-Not-Cache') !== '1') {
                            return cache.put(appShellUrl, response);
                        }
                        return undefined;
                    }).catch(function (error) {
                        console.warn('No se pudo guardar la página de inicio para uso offline:', error);
                    });
                });
            })
            .then(function () {
                return self.skipWaiting();
            })
            .catch(function (error) {
                console.error('No se pudo preparar la caché offline:', error);
                throw error;
            })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (cacheNames) {
            return Promise.all(cacheNames.map(function (cacheName) {
                if (cacheName.indexOf('registro-venta-') === 0 && cacheName !== CACHE_NAME) {
                    return caches.delete(cacheName);
                }
                return Promise.resolve(false);
            }));
        }).then(function () {
            return self.clients.claim();
        })
    );
});

self.addEventListener('sync', function (event) {
    if (event.tag === 'registro-venta-offline-actions') {
        event.waitUntil(syncOutbox());
    }
});

self.addEventListener('message', function (event) {
    if (event.data && event.data.type === 'sync-offline-actions') {
        event.waitUntil(syncOutbox());
    }
});

self.addEventListener('fetch', function (event) {
    var request = event.request;
    var requestUrl = new URL(request.url);

    if (request.method !== 'GET'
        || requestUrl.origin !== self.location.origin
        || requestUrl.href.indexOf(self.registration.scope) !== 0) {
        return;
    }

    event.respondWith(
        fetch(request).then(function (response) {
            if (response.ok && response.type === 'basic' &&
                response.headers.get('X-Offline-Do-Not-Cache') !== '1') {
                var responseToCache = response.clone();
                return caches.open(CACHE_NAME).then(function (cache) {
                    return cache.put(request, responseToCache);
                }).catch(function (error) {
                    console.error('No se pudo guardar la respuesta en caché:', error);
                }).then(function () {
                    return response;
                });
            }
            if (response.headers.get('X-Offline-Do-Not-Cache') === '1') {
                return getCachedResponse(request).then(function (cachedResponse) {
                    return cachedResponse || response;
                });
            }
            return response;
        }, function () {
            return getCachedResponse(request).then(function (cachedResponse) {
                return cachedResponse || Response.error();
            });
        })
    );
});

function getCachedResponse(request) {
    return caches.match(request).then(function (cachedResponse) {
        if (cachedResponse || request.mode !== 'navigate') {
            return cachedResponse;
        }
        var pageUrl = new URL(request.url);
        pageUrl.search = '';
        pageUrl.hash = '';
        return caches.match(pageUrl.href).then(function (page) {
            return page || caches.match(new URL(APP_SHELL_URL, self.registration.scope).href);
        });
    });
}

function openOutboxDatabase() {
    return new Promise(function (resolve, reject) {
        var request = indexedDB.open(OUTBOX_DATABASE, 1);
        request.onupgradeneeded = function () {
            if (!request.result.objectStoreNames.contains(OUTBOX_STORE)) {
                request.result.createObjectStore(OUTBOX_STORE, { keyPath: 'id' });
            }
        };
        request.onsuccess = function () {
            resolve(request.result);
        };
        request.onerror = function () {
            reject(request.error || new Error('No se pudo abrir la bandeja offline.'));
        };
    });
}

function getNextOutboxEntry(database) {
    return new Promise(function (resolve, reject) {
        var transaction = database.transaction(OUTBOX_STORE, 'readwrite');
        var store = transaction.objectStore(OUTBOX_STORE);
        var request = store.getAll();
        request.onsuccess = function () {
            var now = Date.now();
            var entry = request.result
                .filter(function (candidate) {
                    return candidate.state === 'queued' ||
                        (candidate.state === 'sending' && now - candidate.updatedAt > 60000);
                })
                .sort(function (left, right) {
                    return left.createdAt - right.createdAt;
                })[0];
            if (!entry) {
                resolve(null);
                return;
            }
            entry.state = 'sending';
            entry.updatedAt = now;
            store.put(entry);
            resolve(entry);
        };
        request.onerror = function () {
            reject(request.error || new Error('No se pudo leer la bandeja offline.'));
        };
    });
}

function updateOutboxEntry(database, entry) {
    return new Promise(function (resolve, reject) {
        var transaction = database.transaction(OUTBOX_STORE, 'readwrite');
        var request = transaction.objectStore(OUTBOX_STORE).put(entry);
        request.onsuccess = function () {
            resolve();
        };
        request.onerror = function () {
            reject(request.error || new Error('No se pudo actualizar la bandeja offline.'));
        };
    });
}

function removeOutboxEntry(database, id) {
    return new Promise(function (resolve, reject) {
        var transaction = database.transaction(OUTBOX_STORE, 'readwrite');
        var request = transaction.objectStore(OUTBOX_STORE).delete(id);
        request.onsuccess = function () {
            resolve();
        };
        request.onerror = function () {
            reject(request.error || new Error('No se pudo retirar la operación sincronizada.'));
        };
    });
}

function syncOutbox() {
    return openOutboxDatabase().then(function (database) {
        function sendNext() {
            return getNextOutboxEntry(database).then(function (entry) {
                if (!entry) {
                    database.close();
                    return notifyClients();
                }
                var body = new FormData();
                entry.fields.forEach(function (field) {
                    if (field.filename) {
                        body.append(field.name, field.value, field.filename);
                    } else {
                        body.append(field.name, field.value);
                    }
                });
                var responseReceived = false;
                var responseStatus = 0;
                return fetch(entry.url, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-Offline-Operation-ID': entry.id }
                }).then(function (response) {
                    responseReceived = true;
                    responseStatus = response.status;
                    return response.json().then(function (result) {
                        if (response.ok && result.ok) {
                            return removeOutboxEntry(database, entry.id).then(sendNext);
                        }
                        entry.state = response.status >= 500 ? 'queued' : 'failed';
                        entry.error = result.message || 'El servidor no pudo guardar esta operación.';
                        entry.updatedAt = Date.now();
                        return updateOutboxEntry(database, entry).then(function () {
                            database.close();
                            if (entry.state === 'queued') {
                                var retryError = new Error(entry.error);
                                retryError.retryLater = true;
                                throw retryError;
                            }
                            return notifyClients();
                        });
                    });
                }).catch(function (error) {
                    if (error && error.retryLater) {
                        throw error;
                    }
                    entry.state = responseReceived && responseStatus < 500 ? 'failed' : 'queued';
                    entry.error = responseReceived
                        ? 'El servidor devolvió una respuesta que no se pudo interpretar.'
                        : entry.error;
                    entry.updatedAt = Date.now();
                    return updateOutboxEntry(database, entry).then(function () {
                        database.close();
                        if (entry.state === 'queued') {
                            throw error;
                        }
                        return notifyClients();
                    });
                });
            });
        }
        return sendNext();
    });
}

function notifyClients() {
    return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
        clients.forEach(function (client) {
            client.postMessage({ type: 'offline-sync-updated' });
        });
    });
}
