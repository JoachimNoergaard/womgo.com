(function () {
    const tripId = new URLSearchParams(window.location.search).get('id');
    if (!tripId) {
        return;
    }

    const storageKey = 'womgo-trip-scroll-' + tripId;
    const maxAgeMs = 30 * 60 * 1000;

    function saveTripScroll() {
        try {
            sessionStorage.setItem(
                storageKey,
                JSON.stringify({ y: window.scrollY, at: Date.now() }),
            );
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function restoreTripScroll() {
        let raw = null;
        try {
            raw = sessionStorage.getItem(storageKey);
        } catch (e) {
            return;
        }
        if (raw === null) {
            return;
        }
        try {
            sessionStorage.removeItem(storageKey);
        } catch (e) {
            // ignore
        }
        let payload;
        try {
            payload = JSON.parse(raw);
        } catch (e) {
            return;
        }
        if (!payload || typeof payload.y !== 'number' || typeof payload.at !== 'number') {
            return;
        }
        if (Date.now() - payload.at > maxAgeMs) {
            return;
        }
        const y = Math.max(0, Math.round(payload.y));
        const maxY = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
        window.scrollTo(0, Math.min(y, maxY));
    }

    function scheduleRestore() {
        if (document.getElementById('itinerary-root')) {
            return;
        }
        requestAnimationFrame(function () {
            requestAnimationFrame(restoreTripScroll);
        });
    }

    window.womgoRestoreTripScroll = restoreTripScroll;

    document.addEventListener(
        'click',
        function (e) {
            const link = e.target.closest('a[href]');
            if (!link) {
                return;
            }
            try {
                const url = new URL(link.href, window.location.origin);
                if (!url.pathname.endsWith('item-edit.php')) {
                    return;
                }
            } catch (err) {
                return;
            }
            saveTripScroll();
        },
        true,
    );

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scheduleRestore);
    } else {
        scheduleRestore();
    }
})();
