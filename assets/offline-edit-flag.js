(function () {
    'use strict';

    var REFRESH_FLAG_PREFIX = 'womgo-offline-refresh-';
    var tripId = document.body.getAttribute('data-trip-id') || '';
    if (tripId === '') {
        return;
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.tagName !== 'FORM') {
            return;
        }
        var method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method !== 'post') {
            return;
        }
        try {
            sessionStorage.setItem(REFRESH_FLAG_PREFIX + tripId, '1');
        } catch (e) {
            // ignore quota / private mode
        }
    }, true);
})();
