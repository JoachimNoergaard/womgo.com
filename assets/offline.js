(function () {
    'use strict';

    var OFFLINE_KEY_PREFIX = 'womgo-offline-trip-';
    var OFFLINE_INDEX_KEY = 'womgo-offline-index';
    var REFRESH_FLAG_PREFIX = 'womgo-offline-refresh-';
    var OFFLINE_CACHE_NAME = 'womgo-offline-v7';
    var REVISION_POLL_MS = 30000;

    var activeTripRefresh = null;

    function markOfflineRefreshNeeded(tripId) {
        if (!tripId) {
            return;
        }
        try {
            sessionStorage.setItem(REFRESH_FLAG_PREFIX + tripId, '1');
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function offlineRefreshPending(tripId) {
        try {
            if (sessionStorage.getItem(REFRESH_FLAG_PREFIX + tripId) === '1') {
                return true;
            }
        } catch (e) {
            // ignore
        }
        try {
            return new URLSearchParams(window.location.search).get('offlineRefresh') === '1';
        } catch (e) {
            return false;
        }
    }

    function clearOfflineRefreshPending(tripId) {
        try {
            sessionStorage.removeItem(REFRESH_FLAG_PREFIX + tripId);
        } catch (e) {
            // ignore
        }
        try {
            var url = new URL(window.location.href);
            if (url.searchParams.get('offlineRefresh') !== '1') {
                return;
            }
            url.searchParams.delete('offlineRefresh');
            var next = url.pathname + url.search + url.hash;
            window.history.replaceState(null, '', next);
        } catch (e) {
            // ignore
        }
    }

    window.womgoOffline = {
        markRefreshNeeded: markOfflineRefreshNeeded,
        refreshIfSaved: function (tripId) {
            if (activeTripRefresh && (!tripId || activeTripRefresh.tripId === tripId)) {
                return activeTripRefresh.refreshIfSaved();
            }
            if (tripId) {
                markOfflineRefreshNeeded(tripId);
            }
            return Promise.resolve();
        },
    };

    function supportsOffline() {
        return 'serviceWorker' in navigator && 'caches' in window;
    }

    function storageKey(tripId) {
        return OFFLINE_KEY_PREFIX + tripId;
    }

    function readRecord(tripId) {
        try {
            var raw = localStorage.getItem(storageKey(tripId));
            if (!raw) {
                return null;
            }
            var parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object' || !Array.isArray(parsed.urls)) {
                return null;
            }
            return parsed;
        } catch (e) {
            return null;
        }
    }

    function writeRecord(tripId, record) {
        try {
            localStorage.setItem(storageKey(tripId), JSON.stringify(record));
            updateOfflineIndex(tripId, record);
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function updateOfflineIndex(tripId, record) {
        var index = [];
        try {
            var raw = localStorage.getItem(OFFLINE_INDEX_KEY);
            if (raw) {
                var parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    index = parsed;
                }
            }
        } catch (e) {
            index = [];
        }
        index = index.filter(function (entry) {
            return entry && entry.id !== tripId;
        });
        index.push({
            id: tripId,
            name: record.name || 'Trip',
            pageUrl: record.pageUrl || '',
            savedAt: record.savedAt || Date.now(),
        });
        index.sort(function (a, b) {
            return (b.savedAt || 0) - (a.savedAt || 0);
        });
        localStorage.setItem(OFFLINE_INDEX_KEY, JSON.stringify(index));
    }

    function removeFromOfflineIndex(tripId) {
        try {
            var raw = localStorage.getItem(OFFLINE_INDEX_KEY);
            if (!raw) {
                return;
            }
            var index = JSON.parse(raw);
            if (!Array.isArray(index)) {
                return;
            }
            index = index.filter(function (entry) {
                return entry && entry.id !== tripId;
            });
            localStorage.setItem(OFFLINE_INDEX_KEY, JSON.stringify(index));
        } catch (e) {
            // ignore
        }
    }

    function rebuildOfflineIndex() {
        var index = [];
        try {
            var i;
            for (i = 0; i < localStorage.length; i += 1) {
                var key = localStorage.key(i);
                if (!key || key.indexOf(OFFLINE_KEY_PREFIX) !== 0) {
                    continue;
                }
                var tripId = key.slice(OFFLINE_KEY_PREFIX.length);
                var record = readRecord(tripId);
                if (!record) {
                    continue;
                }
                index.push({
                    id: tripId,
                    name: record.name || 'Trip',
                    pageUrl: record.pageUrl || '',
                    savedAt: record.savedAt || 0,
                });
            }
            index.sort(function (a, b) {
                return (b.savedAt || 0) - (a.savedAt || 0);
            });
            localStorage.setItem(OFFLINE_INDEX_KEY, JSON.stringify(index));
        } catch (e) {
            // ignore
        }
    }

    function clearRecord(tripId) {
        try {
            localStorage.removeItem(storageKey(tripId));
            removeFromOfflineIndex(tripId);
        } catch (e) {
            // ignore
        }
    }

    function resolveUrl(href) {
        if (!href) {
            return null;
        }
        try {
            return new URL(href, window.location.href).href.split('#')[0];
        } catch (e) {
            return null;
        }
    }

    function collectCacheableUrls() {
        var urls = new Set();
        var pageUrl = resolveUrl(window.location.pathname + window.location.search);
        if (pageUrl) {
            urls.add(pageUrl);
        }

        var offlineStart = resolveUrl('offline-start.html');
        if (offlineStart) {
            urls.add(offlineStart);
        }

        document.querySelectorAll('img[src]').forEach(function (img) {
            var src = img.getAttribute('src') || '';
            if (src.indexOf('file.php') !== -1 || src.indexOf('assets/') !== -1) {
                var abs = resolveUrl(src);
                if (abs) {
                    urls.add(abs);
                }
            }
        });

        document.querySelectorAll('a[href]').forEach(function (link) {
            var href = link.getAttribute('href') || '';
            if (href.indexOf('file.php') !== -1) {
                var abs = resolveUrl(href);
                if (abs) {
                    urls.add(abs);
                }
            }
        });

        document.querySelectorAll('link[rel="stylesheet"]').forEach(function (link) {
            var abs = resolveUrl(link.href);
            if (abs) {
                urls.add(abs);
            }
        });

        document.querySelectorAll('script[src]').forEach(function (script) {
            var abs = resolveUrl(script.src);
            if (abs) {
                urls.add(abs);
            }
        });

        if (document.querySelector('[data-attachment-view="browser"]')) {
            ['assets/vendor/pdfjs/pdf.min.js', 'assets/vendor/pdfjs/pdf.worker.min.js'].forEach(function (path) {
                var pdfAbs = resolveUrl(path);
                if (pdfAbs) {
                    urls.add(pdfAbs);
                }
            });
        }

        return Array.from(urls);
    }

    function formatWhen(ts) {
        try {
            return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(ts));
        } catch (e) {
            return new Date(ts).toLocaleString();
        }
    }

    function isIosSafariNotStandalone() {
        var ua = navigator.userAgent || '';
        var isIos = /iPhone|iPod|iPad/i.test(ua)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        if (!isIos) {
            return false;
        }
        var standalone = window.navigator.standalone === true
            || window.matchMedia('(display-mode: standalone)').matches;
        return !standalone;
    }

    function registerServiceWorker(swUrl) {
        if (!supportsOffline()) {
            return Promise.resolve(null);
        }
        return navigator.serviceWorker.register(swUrl).catch(function () {
            return null;
        });
    }

    function offlineCacheHasTripPage(urls) {
        if (!urls || urls.length === 0) {
            return Promise.resolve(false);
        }
        var tripPageUrl = null;
        var i;
        for (i = 0; i < urls.length; i += 1) {
            if (urls[i].indexOf('trip.php') !== -1) {
                tripPageUrl = urls[i];
                break;
            }
        }
        if (!tripPageUrl) {
            tripPageUrl = urls[0];
        }
        return caches.open(OFFLINE_CACHE_NAME).then(function (cache) {
            return cache.match(tripPageUrl).then(function (response) {
                if (response) {
                    return true;
                }
                var currentPage = resolveUrl(window.location.pathname + window.location.search);
                if (currentPage && currentPage !== tripPageUrl) {
                    return cache.match(currentPage).then(function (currentMatch) {
                        return !!currentMatch;
                    });
                }
                return false;
            });
        }).catch(function () {
            return false;
        });
    }

    function getServiceWorkerController() {
        if (navigator.serviceWorker.controller) {
            return Promise.resolve(navigator.serviceWorker.controller);
        }
        return new Promise(function (resolve, reject) {
            var timeout = setTimeout(function () {
                navigator.serviceWorker.removeEventListener('controllerchange', onControllerChange);
                reject(new Error('no-controller'));
            }, 15000);
            function onControllerChange() {
                if (!navigator.serviceWorker.controller) {
                    return;
                }
                clearTimeout(timeout);
                navigator.serviceWorker.removeEventListener('controllerchange', onControllerChange);
                resolve(navigator.serviceWorker.controller);
            }
            navigator.serviceWorker.addEventListener('controllerchange', onControllerChange);
            navigator.serviceWorker.ready.then(function () {
                if (navigator.serviceWorker.controller) {
                    clearTimeout(timeout);
                    navigator.serviceWorker.removeEventListener('controllerchange', onControllerChange);
                    resolve(navigator.serviceWorker.controller);
                }
            });
        });
    }

    function postCacheTrip(tripId, urls) {
        return getServiceWorkerController().then(function (controller) {
            controller.postMessage({ type: 'cacheTrip', tripId: tripId, urls: urls });
        });
    }

    function postRemoveTrip(urls) {
        return getServiceWorkerController().then(function (controller) {
            controller.postMessage({ type: 'removeTrip', urls: urls });
        }).catch(function () {
            // ignore if the worker is unavailable during removal
        });
    }

    function initTripOffline() {
        var wrap = document.getElementById('tripOfflineWrap');
        if (!wrap) {
            return;
        }

        var tripId = wrap.getAttribute('data-trip-id') || '';
        var tripName = wrap.getAttribute('data-trip-name') || '';
        var swUrl = wrap.getAttribute('data-sw-url') || '/sw.js';
        var contentRevision = wrap.getAttribute('data-content-revision') || '';
        var revisionUrl = wrap.getAttribute('data-revision-url') || '';
        var revisionPollTimer = null;
        var labels = {};
        try {
            labels = JSON.parse(wrap.getAttribute('data-labels') || '{}');
        } catch (e) {
            labels = {};
        }

        function label(key, vars) {
            var text = labels[key] || key;
            if (vars) {
                Object.keys(vars).forEach(function (name) {
                    text = text.split('{' + name + '}').join(String(vars[name]));
                });
            }
            return text;
        }

        var btn = document.getElementById('tripOfflineBtn');
        var panel = document.getElementById('tripOfflinePanel');
        var statusText = document.getElementById('tripOfflineStatusText');
        var progressBar = document.getElementById('tripOfflineProgress');
        var removeBtn = document.getElementById('tripOfflineRemoveBtn');
        var iosHint = document.getElementById('tripOfflineIosHint');
        var banner = document.getElementById('tripOfflineBanner');
        var bannerText = document.getElementById('tripOfflineBannerText');
        var saving = false;
        var viewingOffline = false;

        if (!btn || !panel || !statusText || !tripId) {
            return;
        }

        if (!supportsOffline()) {
            btn.disabled = true;
            btn.setAttribute('aria-label', label('unsupported'));
            btn.title = label('unsupported');
            return;
        }

        function setPanelProgress(visible, done, total) {
            if (!progressBar) {
                return;
            }
            if (!visible) {
                progressBar.hidden = true;
                return;
            }
            progressBar.hidden = false;
            progressBar.value = total > 0 ? done : 0;
            progressBar.max = total > 0 ? total : 1;
        }

        function setBtnState(state) {
            btn.classList.remove('is-saving', 'is-saved', 'is-error');
            if (state) {
                btn.classList.add(state);
            }
        }

        function showPanel(show) {
            if (show) {
                if (!panel.open && typeof panel.showModal === 'function') {
                    panel.showModal();
                }
            } else if (panel.open && typeof panel.close === 'function') {
                panel.close();
            }
            wrap.classList.toggle('is-open', show);
            btn.setAttribute('aria-expanded', show ? 'true' : 'false');
            if (!show && !saving) {
                setPanelProgress(false);
            }
        }

        function renderSaved(record, options) {
            var openPanel = options && options.openPanel;
            clearUpdating();
            setBtnState('is-saved');
            statusText.textContent = label('saved_at', { when: formatWhen(record.savedAt) });
            btn.setAttribute('aria-label', label('saved_at', { when: formatWhen(record.savedAt) }));
            btn.title = label('saved');
            setPanelProgress(false);
            if (removeBtn) {
                removeBtn.hidden = false;
            }
            if (iosHint) {
                iosHint.hidden = !isIosSafariNotStandalone();
            }
            if (openPanel) {
                showPanel(true);
            }
        }

        function renderIdle() {
            setBtnState('');
            statusText.textContent = label('save');
            btn.setAttribute('aria-label', label('save'));
            btn.title = label('save');
            setPanelProgress(false);
            if (removeBtn) {
                removeBtn.hidden = true;
            }
            if (iosHint) {
                iosHint.hidden = true;
            }
            showPanel(false);
        }

        function renderSaving(done, total, failed, options) {
            var openPanel = !options || options.openPanel !== false;
            setBtnState('is-saving');
            clearUpdating();
            var msg = label('saving', { done: done, total: total });
            if (failed > 0) {
                msg += ' ' + label('partial', { failed: failed });
            }
            statusText.textContent = msg;
            btn.setAttribute('aria-label', msg);
            btn.title = msg;
            setPanelProgress(true, done, total);
            if (removeBtn) {
                removeBtn.hidden = true;
            }
            if (iosHint) {
                iosHint.hidden = true;
            }
            if (openPanel) {
                showPanel(true);
            }
        }

        function clearUpdating() {
            btn.classList.remove('is-updating');
            btn.removeAttribute('aria-busy');
        }

        function renderUpdating(done, total, failed) {
            clearUpdating();
            btn.classList.add('is-updating');
            btn.setAttribute('aria-busy', 'true');
            var msg = label('updating', { done: done, total: total });
            if (failed > 0) {
                msg += ' ' + label('partial', { failed: failed });
            }
            btn.setAttribute('aria-label', msg);
            btn.title = msg;
        }

        function fetchRevision() {
            if (!revisionUrl) {
                return Promise.resolve(contentRevision || '');
            }
            return fetch(revisionUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            }).then(function (res) {
                return res.json().catch(function () {
                    return {};
                });
            }).then(function (data) {
                if (data && data.ok && typeof data.revision === 'string') {
                    return data.revision;
                }
                return '';
            }).catch(function () {
                return '';
            });
        }

        function shouldRefreshOfflineCopy(record) {
            if (!record) {
                return false;
            }
            if (offlineRefreshPending(tripId)) {
                return true;
            }
            if (!contentRevision) {
                return false;
            }
            if (!record.contentRevision) {
                return true;
            }
            return record.contentRevision !== contentRevision;
        }

        function refreshOfflineCopy(force) {
            var record = readRecord(tripId);
            if (!record || !navigator.onLine) {
                return Promise.resolve();
            }
            if (!force && !shouldRefreshOfflineCopy(record)) {
                return Promise.resolve();
            }
            if (force || offlineRefreshPending(tripId)) {
                clearOfflineRefreshPending(tripId);
            }
            return cacheTrip(collectCacheableUrls(), { silent: true, showLoading: true });
        }

        function ensureOfflineCache(record) {
            if (!record || !navigator.onLine) {
                return Promise.resolve();
            }
            return navigator.serviceWorker.ready.then(function () {
                return offlineCacheHasTripPage(record.urls).then(function (hasCache) {
                    if (!hasCache || shouldRefreshOfflineCopy(record)) {
                        return refreshOfflineCopy(true);
                    }
                });
            });
        }

        function checkRemoteRevision() {
            if (saving || !navigator.onLine || !readRecord(tripId)) {
                return;
            }
            fetchRevision().then(function (rev) {
                if (!rev) {
                    return;
                }
                var record = readRecord(tripId);
                if (!record) {
                    return;
                }
                var known = record.contentRevision || '';
                if (known !== '' && rev === known) {
                    return;
                }
                contentRevision = rev;
                refreshOfflineCopy(true);
            });
        }

        function startRevisionPolling() {
            if (!revisionUrl || revisionPollTimer !== null) {
                return;
            }
            revisionPollTimer = window.setInterval(checkRemoteRevision, REVISION_POLL_MS);
        }

        function stopRevisionPolling() {
            if (revisionPollTimer === null) {
                return;
            }
            window.clearInterval(revisionPollTimer);
            revisionPollTimer = null;
        }

        function renderError() {
            setBtnState('is-error');
            statusText.textContent = label('error');
            setPanelProgress(false);
            if (removeBtn) {
                removeBtn.hidden = true;
            }
            if (iosHint) {
                iosHint.hidden = true;
            }
            showPanel(true);
        }

        function hasOfflineCopy() {
            return readRecord(tripId) !== null;
        }

        function setOfflineViewing(active) {
            viewingOffline = active;
            document.body.classList.toggle('trip-viewing-offline', active);
            if (!banner || !bannerText) {
                return;
            }
            if (!active) {
                banner.hidden = true;
                return;
            }
            bannerText.textContent = hasOfflineCopy()
                ? label('viewing_offline')
                : label('offline_no_copy');
            banner.hidden = false;
        }

        function updateNetworkState() {
            if (!navigator.onLine) {
                setOfflineViewing(true);
                return;
            }
            setOfflineViewing(false);
        }

        function cacheTrip(urls, options) {
            options = options || {};
            var silent = !!options.silent;
            var openPanel = !!options.openPanel;
            var showLoading = !!options.showLoading;
            if (saving) {
                return Promise.resolve();
            }
            saving = true;
            if (openPanel) {
                renderSaving(0, urls.length, 0, { openPanel: true });
            } else if (showLoading) {
                renderUpdating(0, urls.length, 0);
            } else if (!silent) {
                renderSaving(0, urls.length, 0, { openPanel: true });
            }

            return new Promise(function (resolve, reject) {
                function onMessage(event) {
                    var data = event.data;
                    if (!data || data.tripId !== tripId) {
                        return;
                    }
                    if (data.type === 'progress') {
                        if (openPanel) {
                            renderSaving(data.done, data.total, data.failed || 0, { openPanel: true });
                        } else if (showLoading) {
                            renderUpdating(data.done, data.total, data.failed || 0);
                        } else if (!silent) {
                            renderSaving(data.done, data.total, data.failed || 0, { openPanel: true });
                        }
                        return;
                    }
                    if (data.type === 'done' || data.type === 'done_partial') {
                        navigator.serviceWorker.removeEventListener('message', onMessage);
                        clearTimeout(timer);
                        resolve(data);
                    }
                }
                var timer = setTimeout(function () {
                    navigator.serviceWorker.removeEventListener('message', onMessage);
                    reject(new Error('timeout'));
                }, 120000);
                navigator.serviceWorker.addEventListener('message', onMessage);
                postCacheTrip(tripId, urls).catch(function (err) {
                    navigator.serviceWorker.removeEventListener('message', onMessage);
                    clearTimeout(timer);
                    reject(err);
                });
            }).then(function (result) {
                if (result && result.failed === urls.length) {
                    throw new Error('all-failed');
                }
                var previousRecord = readRecord(tripId);
                var cacheResult = result;
                return fetchRevision().then(function (rev) {
                    if (rev) {
                        contentRevision = rev;
                    }
                    var record = {
                        savedAt: Date.now(),
                        urls: urls,
                        name: tripName,
                        pageUrl: resolveUrl(window.location.pathname + window.location.search),
                        contentRevision: contentRevision || '',
                    };
                    writeRecord(tripId, record);
                    if (previousRecord && Array.isArray(previousRecord.urls)) {
                        var newUrlSet = {};
                        urls.forEach(function (url) {
                            newUrlSet[url] = true;
                        });
                        var staleUrls = previousRecord.urls.filter(function (url) {
                            return !newUrlSet[url];
                        });
                        if (staleUrls.length > 0) {
                            postRemoveTrip(staleUrls);
                        }
                    }
                    return { record: record, result: cacheResult };
                });
            }).then(function (payload) {
                var record = payload.record;
                var result = payload.result;
                clearUpdating();
                if (openPanel) {
                    renderSaved(record, { openPanel: true });
                    if (result && result.failed > 0) {
                        statusText.textContent = label('saved_at', { when: formatWhen(record.savedAt) })
                            + ' — ' + label('partial', { failed: result.failed });
                    }
                } else if (showLoading) {
                    renderSaved(record);
                } else if (!silent) {
                    renderSaved(record, { openPanel: true });
                }
            }).catch(function () {
                clearUpdating();
                if (openPanel || !silent) {
                    renderError();
                } else if (showLoading) {
                    var existing = readRecord(tripId);
                    if (existing) {
                        renderSaved(existing);
                    }
                }
            }).finally(function () {
                saving = false;
            });
        }

        btn.setAttribute('aria-label', label('save'));
        btn.title = label('save');

        activeTripRefresh = {
            tripId: tripId,
            refreshIfSaved: function () {
                return refreshOfflineCopy(true);
            },
        };

        registerServiceWorker(swUrl).then(function () {
            rebuildOfflineIndex();
            var record = readRecord(tripId);
            if (record) {
                renderSaved(record);
                showPanel(false);
                ensureOfflineCache(record);
                startRevisionPolling();
            } else {
                renderIdle();
            }
            updateNetworkState();
        });

        window.addEventListener('offline', function () {
            updateNetworkState();
            stopRevisionPolling();
        });

        window.addEventListener('online', function () {
            setOfflineViewing(false);
            if (readRecord(tripId)) {
                startRevisionPolling();
            }
            if (offlineRefreshPending(tripId)) {
                refreshOfflineCopy(true);
                return;
            }
            checkRemoteRevision();
            ensureOfflineCache(readRecord(tripId));
        });

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') {
                checkRemoteRevision();
            }
        });

        document.addEventListener('submit', function (event) {
            if (viewingOffline && event.target && event.target.tagName === 'FORM') {
                event.preventDefault();
                return;
            }
            var form = event.target;
            if (form && form.tagName === 'FORM') {
                var method = (form.getAttribute('method') || 'get').toLowerCase();
                if (method === 'post') {
                    markOfflineRefreshNeeded(tripId);
                }
            }
        }, true);

        btn.addEventListener('click', function () {
            if (saving) {
                return;
            }
            var record = readRecord(tripId);
            if (record) {
                if (!panel.open) {
                    renderSaved(record);
                    showPanel(true);
                } else {
                    showPanel(false);
                }
                return;
            }
            cacheTrip(collectCacheableUrls(), { openPanel: true });
        });

        if (removeBtn) {
            removeBtn.addEventListener('click', function () {
                var record = readRecord(tripId);
                if (record && Array.isArray(record.urls)) {
                    postRemoveTrip(record.urls);
                }
                clearRecord(tripId);
                stopRevisionPolling();
                renderIdle();
                showPanel(false);
            });
        }

        var closeBtn = document.getElementById('tripOfflineDialogClose');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                showPanel(false);
            });
        }

        panel.addEventListener('click', function (event) {
            if (event.target === panel) {
                showPanel(false);
            }
        });

        panel.addEventListener('close', function () {
            wrap.classList.remove('is-open');
            btn.setAttribute('aria-expanded', 'false');
            if (!saving) {
                setPanelProgress(false);
            }
        });
    }

    initTripOffline();
})();
