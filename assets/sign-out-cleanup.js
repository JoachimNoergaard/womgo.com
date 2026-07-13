(function () {
    'use strict';

    try {
        for (var i = localStorage.length - 1; i >= 0; i -= 1) {
            var key = localStorage.key(i);
            if (key && (key.indexOf('womgo-offline-trip-') === 0 || key === 'womgo-offline-index')) {
                localStorage.removeItem(key);
            }
        }
        localStorage.removeItem('womgo-last-view');
    } catch (e) {
        // ignore
    }

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.getRegistrations().then(function (regs) {
            regs.forEach(function (reg) {
                var worker = reg.active || reg.waiting || reg.installing;
                if (worker) {
                    worker.postMessage({ type: 'clearAll' });
                }
            });
        }).catch(function () {
            // ignore
        });
    }

    try {
        var url = new URL(window.location.href);
        if (!url.searchParams.has('signed_out')) {
            return;
        }
        url.searchParams.delete('signed_out');
        var clean = url.pathname + (url.search ? url.search : '') + url.hash;
        window.history.replaceState(null, '', clean || url.pathname);
    } catch (e) {
        // ignore
    }
})();
