/* global self, caches, fetch, Response */

const CACHE_VERSION = 'womgo-offline-v7';
const CACHE_PREFIX = 'womgo-offline-';
const OFFLINE_START_URL = new URL('offline-start.html', self.location).href;

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(CACHE_VERSION).then(function (cache) {
            return cache.add(new Request(OFFLINE_START_URL, { credentials: 'same-origin', cache: 'reload' }));
        }).then(function () {
            self.skipWaiting();
        }),
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(
                keys
                    .filter(function (key) {
                        return key.indexOf(CACHE_PREFIX) === 0 && key !== CACHE_VERSION;
                    })
                    .map(function (key) {
                        return caches.delete(key);
                    }),
            );
        }).then(function () {
            return self.clients.claim();
        }),
    );
});

function cacheRequestForUrl(url, reload) {
    return new Request(url, {
        credentials: 'same-origin',
        cache: reload ? 'reload' : 'default',
    });
}

function cacheOneUrl(cache, url) {
    var request = cacheRequestForUrl(url, true);
    return fetch(request).then(function (response) {
        if (!response || (!response.ok && response.status !== 304)) {
            throw new Error('HTTP ' + (response ? response.status : 0));
        }
        if (response.status === 304) {
            return cacheMatchRequest(cache, request).then(function (cached) {
                if (cached) {
                    return cached;
                }
                throw new Error('HTTP 304 without cache');
            });
        }
        return cache.put(request, response);
    });
}

function broadcastProgress(clients, payload) {
    clients.forEach(function (client) {
        client.postMessage(payload);
    });
}

self.addEventListener('message', function (event) {
    var data = event.data;
    if (!data || !data.type) {
        return;
    }

    if (data.type === 'clearAll') {
        event.waitUntil(
            caches.keys().then(function (keys) {
                return Promise.all(
                    keys
                        .filter(function (key) {
                            return key.indexOf(CACHE_PREFIX) === 0;
                        })
                        .map(function (key) {
                            return caches.delete(key);
                        }),
                );
            }),
        );
        return;
    }

    if (data.type === 'removeTrip' && Array.isArray(data.urls)) {
        event.waitUntil(
            caches.open(CACHE_VERSION).then(function (cache) {
                return Promise.all(
                    data.urls.map(function (url) {
                        return cache.delete(cacheRequestForUrl(url));
                    }),
                );
            }),
        );
        return;
    }

    if (data.type !== 'cacheTrip' || !Array.isArray(data.urls)) {
        return;
    }

    var urls = data.urls;
    var tripId = data.tripId;
    event.waitUntil(
        caches.open(CACHE_VERSION).then(function (cache) {
            var done = 0;
            var failed = 0;
            var errors = [];

            function step(index) {
                if (index >= urls.length) {
                    var finalMsg = {
                        type: failed > 0 ? 'done_partial' : 'done',
                        tripId: tripId,
                        done: done,
                        total: urls.length,
                        failed: failed,
                        errors: errors,
                    };
                    return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
                        broadcastProgress(clients, finalMsg);
                    });
                }

                return cacheOneUrl(cache, urls[index])
                    .catch(function (err) {
                        failed += 1;
                        errors.push({ url: urls[index], message: String(err && err.message ? err.message : err) });
                    })
                    .then(function () {
                        done += 1;
                        return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
                            broadcastProgress(clients, {
                                type: 'progress',
                                tripId: tripId,
                                done: done,
                                total: urls.length,
                                failed: failed,
                            });
                        });
                    })
                    .then(function () {
                        return step(index + 1);
                    });
            }

            return step(0);
        }),
    );
});

function sameOrigin(url) {
    try {
        return new URL(url).origin === self.location.origin;
    } catch (e) {
        return false;
    }
}

function isTripPage(url) {
    try {
        return new URL(url).pathname.endsWith('/trip.php') || new URL(url).pathname.endsWith('trip.php');
    } catch (e) {
        return false;
    }
}

function isOfflineStartPage(url) {
    try {
        var pathname = new URL(url).pathname;
        return pathname.endsWith('/offline-start.html') || pathname.endsWith('offline-start.html');
    } catch (e) {
        return false;
    }
}

function isAppEntry(url) {
    try {
        var pathname = new URL(url).pathname;
        if (pathname === '/' || pathname === '') {
            return true;
        }
        if (pathname.endsWith('/index.php') || pathname.endsWith('index.php')) {
            return true;
        }
        if (pathname.endsWith('/landing.php') || pathname.endsWith('landing.php')) {
            return true;
        }
        if (pathname.endsWith('/login.php') || pathname.endsWith('login.php')) {
            return true;
        }
        return false;
    } catch (e) {
        return false;
    }
}

function isOfflineAsset(url) {
    try {
        var pathname = new URL(url).pathname;
        if (isOfflineStartPage(url)) {
            return true;
        }
        if (pathname.endsWith('/file.php') || pathname.endsWith('file.php')) {
            return true;
        }
        if (pathname.indexOf('/assets/') !== -1) {
            return true;
        }
        if (pathname.endsWith('/style.php') || pathname.endsWith('style.php')) {
            return true;
        }
        if (pathname.endsWith('/sw.js') || pathname.endsWith('sw.js')) {
            return true;
        }
        return false;
    } catch (e) {
        return false;
    }
}

function tripIdFromUrl(url) {
    try {
        return new URL(url).searchParams.get('id');
    } catch (e) {
        return null;
    }
}

function fileCacheKey(url) {
    try {
        var parsed = new URL(url);
        var pathname = parsed.pathname;
        if (!pathname.endsWith('/file.php') && !pathname.endsWith('file.php')) {
            return null;
        }
        var kind = parsed.searchParams.get('kind');
        if (!kind) {
            return null;
        }
        var id = parsed.searchParams.get('id') || parsed.searchParams.get('trip') || '';
        var version = parsed.searchParams.get('v') || '';
        return kind + '|' + id + '|' + version;
    } catch (e) {
        return null;
    }
}

function cacheMatchRequest(cache, request) {
    return cache.match(request).then(function (cached) {
        if (cached) {
            return cached;
        }
        return cache.match(request.url);
    });
}

function matchOfflineStart(cache) {
    return cacheMatchRequest(cache, new Request(OFFLINE_START_URL, { credentials: 'same-origin' }))
        .then(function (cached) {
            if (cached) {
                return cached;
            }
            return cache.keys().then(function (keys) {
                var i;
                for (i = 0; i < keys.length; i += 1) {
                    if (keys[i].url.indexOf('offline-start.html') !== -1) {
                        return cache.match(keys[i]);
                    }
                }
                return undefined;
            });
        });
}

function matchFileCache(cache, request) {
    return cacheMatchRequest(cache, request).then(function (cached) {
        if (cached) {
            return cached;
        }
        var key = fileCacheKey(request.url);
        if (!key) {
            return undefined;
        }
        return cache.keys().then(function (keys) {
            var i;
            for (i = 0; i < keys.length; i += 1) {
                if (fileCacheKey(keys[i].url) === key) {
                    return cache.match(keys[i]);
                }
            }
            return undefined;
        });
    });
}

function matchTripPageCache(cache, request) {
    return cacheMatchRequest(cache, request).then(function (cached) {
        if (cached) {
            return cached;
        }
        var tripId = tripIdFromUrl(request.url);
        if (!tripId) {
            return undefined;
        }
        return cache.keys().then(function (keys) {
            var i;
            for (i = 0; i < keys.length; i += 1) {
                var keyUrl = keys[i].url;
                if (!isTripPage(keyUrl)) {
                    continue;
                }
                if (tripIdFromUrl(keyUrl) === tripId) {
                    return cache.match(keys[i]);
                }
            }
            return undefined;
        });
    });
}

function networkFirstWithCacheFallback(request) {
    return caches.open(CACHE_VERSION).then(function (cache) {
        return fetch(request)
            .then(function (response) {
                if (response && response.ok) {
                    cache.put(request, response.clone());
                }
                return response;
            })
            .catch(function () {
                return matchTripPageCache(cache, request).then(function (cached) {
                    return cached || Response.error();
                });
            });
    });
}

function appEntryWithOfflineStart(request) {
    return caches.open(CACHE_VERSION).then(function (cache) {
        return fetch(request)
            .then(function (response) {
                // Pass through any network response (including redirects and HTTP
                // errors). Only fall back to the offline start page when fetch fails
                // entirely (no connection), not when the server returns 4xx/5xx.
                return response;
            })
            .catch(function () {
                return matchOfflineStart(cache).then(function (cached) {
                    return cached || Response.error();
                });
            });
    });
}

function offlineStartWithCacheFallback(request) {
    return caches.open(CACHE_VERSION).then(function (cache) {
        return matchOfflineStart(cache).then(function (cached) {
            if (cached) {
                return cached;
            }
            return fetch(request).catch(function () {
                return Response.error();
            });
        });
    });
}

function cacheFirstWithNetworkFallback(request) {
    return caches.open(CACHE_VERSION).then(function (cache) {
        return matchFileCache(cache, request).then(function (cached) {
            if (cached) {
                return cached;
            }
            return fetch(request)
                .then(function (response) {
                    if (response && response.ok) {
                        cache.put(request, response.clone());
                    }
                    return response;
                })
                .catch(function () {
                    return Response.error();
                });
        });
    });
}

self.addEventListener('fetch', function (event) {
    if (event.request.method !== 'GET' || !sameOrigin(event.request.url)) {
        return;
    }

    var isNavigation = event.request.mode === 'navigate' || event.request.destination === 'document';

    if (isOfflineStartPage(event.request.url)) {
        event.respondWith(offlineStartWithCacheFallback(event.request));
        return;
    }

    if (isAppEntry(event.request.url) && isNavigation) {
        event.respondWith(appEntryWithOfflineStart(event.request));
        return;
    }

    if (isTripPage(event.request.url) && isNavigation) {
        event.respondWith(networkFirstWithCacheFallback(event.request));
        return;
    }

    if (isOfflineAsset(event.request.url)) {
        event.respondWith(cacheFirstWithNetworkFallback(event.request));
    }
});
