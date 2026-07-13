(function () {
    'use strict';

    // Remember the last trip or trips list the user viewed so the app can
    // resume there on next launch (see offline-start.html).
    try {
        var path = window.location.pathname;
        var isList = path === '/' || /(?:^|\/)index\.php$/.test(path) || /(?:^|\/)landing\.php$/.test(path);
        var isTrip = /(?:^|\/)trip\.php$/.test(path);
        if (isList || isTrip) {
            localStorage.setItem('womgo-last-view', path + window.location.search);
        }
    } catch (e) {
        // ignore storage errors
    }

    if (!('serviceWorker' in navigator)) {
        return;
    }

    var script = document.currentScript;
    var swUrl = (script && script.getAttribute('data-sw-url')) || 'sw.js';

    navigator.serviceWorker.register(swUrl).catch(function () {
        // ignore — offline features unavailable until registration succeeds
    });
})();
