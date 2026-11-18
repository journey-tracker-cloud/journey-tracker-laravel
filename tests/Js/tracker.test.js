const { test, beforeEach } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

const trackerSource = readFileSync(join(__dirname, '../../resources/dist/tracker.min.js'), 'utf8').trim().replace(/;$/, '');

let requests;
let listeners;

function navigateTo(url) {
    const [pathname, search] = url.split('?');

    global.location.pathname = pathname;
    global.location.search = search ? '?' + search : '';
}

function startTracker(url = '/blog?page=2&utm_source=mail') {
    requests = [];
    listeners = {};

    global.location = { pathname: '', search: '' };
    navigateTo(url);

    global.fetch = (endpoint, options) => {
        requests.push({ endpoint, body: JSON.parse(options.body) });

        return Promise.resolve();
    };

    global.history = {
        pushState: (state, title, pushedUrl) => navigateTo(pushedUrl),
        replaceState: (state, title, replacedUrl) => navigateTo(replacedUrl),
    };

    global.window = { addEventListener: (event, listener) => (listeners[event] = listener) };

    eval(trackerSource)({ token: 'visit-token', heartbeat: '/heartbeat', confirm: '/confirm', query: ['^page$'] });
}

function afterTimers() {
    return new Promise((resolve) => setTimeout(resolve, 5));
}

function heartbeats() {
    return requests.filter((request) => request.endpoint === '/heartbeat');
}

beforeEach(() => startTracker());

test('confirms the page view as soon as it runs', () => {
    assert.deepEqual(requests, [{ endpoint: '/confirm', body: { token: 'visit-token' } }]);
});

test('sends a heartbeat when a tracked query parameter changes', async () => {
    history.pushState({}, '', '/blog?page=3&utm_source=mail');

    await afterTimers();

    assert.deepEqual(heartbeats(), [
        { endpoint: '/heartbeat', body: { token: 'visit-token', path: '/blog', query: '?page=3&utm_source=mail' } },
    ]);
});

test('sends a heartbeat when the path changes through replaceState', async () => {
    history.replaceState({}, '', '/recipes');

    await afterTimers();

    assert.equal(heartbeats().length, 1);
    assert.equal(heartbeats()[0].body.path, '/recipes');
});

test('sends nothing when only an untracked query parameter changes', async () => {
    history.pushState({}, '', '/blog?page=2&utm_source=social');

    await afterTimers();

    assert.deepEqual(heartbeats(), []);
});

test('sends nothing on a popstate caused by a hash change', async () => {
    listeners.hashchange();
    listeners.popstate();

    await afterTimers();

    assert.deepEqual(heartbeats(), []);
});

test('sends a heartbeat on back or forward navigation', async () => {
    navigateTo('/about');
    listeners.popstate();

    await afterTimers();

    assert.equal(heartbeats().length, 1);
    assert.equal(heartbeats()[0].body.path, '/about');
});

test('sends a heartbeat when a page is restored from the back-forward cache', () => {
    listeners.pageshow({ persisted: true });

    assert.equal(heartbeats().length, 1);
});

test('sends nothing on a normal page show', () => {
    listeners.pageshow({ persisted: false });

    assert.deepEqual(heartbeats(), []);
});
