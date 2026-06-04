(function () {
    'use strict';

    function startVerifyPoll() {
        var form = document.getElementById('authVerifyPollForm');
        if (!form) {
            return;
        }

        var statusEl = document.getElementById('authVerifyPollStatus');
        var intervalMs = 5000;
        var durationMs = 60000;
        var rawDuration = form.getAttribute('data-verify-poll-duration-ms');
        var rawInterval = form.getAttribute('data-verify-poll-interval-ms');
        if (rawDuration !== null && rawDuration !== '') {
            var parsedDuration = parseInt(rawDuration, 10);
            if (!isNaN(parsedDuration) && parsedDuration > 0) {
                durationMs = parsedDuration;
            }
        }
        if (rawInterval !== null && rawInterval !== '') {
            var parsedInterval = parseInt(rawInterval, 10);
            if (!isNaN(parsedInterval) && parsedInterval > 0) {
                intervalMs = parsedInterval;
            }
        }
        var startedAt = Date.now();
        var stopped = false;
        var timerId = null;

        function setStatus(message) {
            if (statusEl) {
                statusEl.textContent = message;
            }
        }

        function shouldContinue() {
            return !stopped && (Date.now() - startedAt) < durationMs;
        }

        function scheduleNext(delay) {
            if (timerId !== null) {
                window.clearTimeout(timerId);
            }
            if (!shouldContinue()) {
                setStatus('Still waiting — open the link on your phone or tap the button below once you have.');
                return;
            }
            timerId = window.setTimeout(pollOnce, delay);
        }

        function pollOnce() {
            if (!shouldContinue()) {
                setStatus('Still waiting — open the link on your phone or tap the button below once you have.');
                return;
            }

            setStatus('Checking whether the link has been opened…');

            var body = new FormData(form);
            body.append('verify_poll', '1');

            fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                },
            })
                .then(function (res) {
                    return res.json().catch(function () {
                        return null;
                    });
                })
                .then(function (data) {
                    if (data && data.status === 'verified' && typeof data.redirect === 'string' && data.redirect !== '') {
                        stopped = true;
                        setStatus('Link verified — signing you in…');
                        window.location.href = data.redirect;
                        return;
                    }
                    if (!shouldContinue()) {
                        setStatus('Still waiting — open the link on your phone or tap the button below once you have.');
                        return;
                    }
                    setStatus('Waiting for you to open the link…');
                    scheduleNext(intervalMs);
                })
                .catch(function () {
                    if (!shouldContinue()) {
                        setStatus('Still waiting — open the link on your phone or tap the button below once you have.');
                        return;
                    }
                    setStatus('Waiting for you to open the link…');
                    scheduleNext(intervalMs);
                });
        }

        pollOnce();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startVerifyPoll);
    } else {
        startVerifyPoll();
    }
})();
