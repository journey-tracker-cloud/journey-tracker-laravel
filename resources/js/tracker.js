(function (config) {
    let hashJustChanged = false;
    let lastTrackedLocation = trackedLocation();

    function trackedQuery() {
        const kept = [];

        new URLSearchParams(location.search).forEach((value, key) => {
            const name = key.split('[')[0];

            if (config.query.some((pattern) => new RegExp(pattern).test(name))) {
                kept.push(key + '=' + value);
            }
        });

        return kept.sort().join('&');
    }

    function trackedLocation() {
        return location.pathname + '?' + trackedQuery();
    }

    function post(url, body) {
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        }).catch(() => {});
    }

    function sendHeartbeat() {
        post(config.heartbeat, { token: config.token, path: location.pathname, query: location.search });
    }

    function sendConfirmation() {
        post(config.confirm, { token: config.token });
    }

    function trackNavigation() {
        if (trackedLocation() === lastTrackedLocation) {
            return;
        }

        lastTrackedLocation = trackedLocation();
        sendHeartbeat();
    }

    function followHistory(method) {
        try {
            const original = history[method];

            if (typeof original !== 'function') {
                return;
            }

            history[method] = function () {
                const result = original.apply(this, arguments);
                setTimeout(trackNavigation, 0);

                return result;
            };
        } catch (error) {}
    }

    sendConfirmation();

    followHistory('pushState');
    followHistory('replaceState');

    window.addEventListener('hashchange', () => {
        hashJustChanged = true;
    });

    window.addEventListener('popstate', () => {
        setTimeout(() => {
            if (hashJustChanged) {
                hashJustChanged = false;

                return;
            }

            lastTrackedLocation = trackedLocation();
            sendHeartbeat();
        }, 0);
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            sendHeartbeat();
        }
    });
})
