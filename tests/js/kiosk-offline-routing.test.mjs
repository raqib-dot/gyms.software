import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { transformSync } from 'esbuild';

const source = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

const requestStart = source.indexOf('const requestJson = async (');
const requestSource = source.slice(requestStart, source.indexOf('const readJson = async (', requestStart));

test('the kiosk asks the gym server first and the PC only when the server cannot be reached', () => {
    assert.notEqual(requestStart, -1);

    const cloudFirst = requestSource.indexOf('shouldTryCloudFirst(offline)');
    const hub = requestSource.indexOf('if (shouldTryHub(offline))');
    assert.notEqual(cloudFirst, -1);
    assert.notEqual(hub, -1);
    assert.ok(cloudFirst < hub, 'the server is tried before the PC');

    // Back on the server as soon as it answers: a server marked down is asked again every few seconds.
    assert.match(source, /reachability\.cloudUp \|\| Date\.now\(\) - reachability\.cloudCheckedAt >= offline\.cloudProbeIntervalMs/);
});

test('a change whose answer from the server never came is not sent to the PC as well', () => {
    assert.match(requestSource, /if \(cloudWasUp && method !== 'GET'\) \{\s+throw new Error\('The connection to the gym dropped\. Please try again\.'\);/);
});

test('the kiosk watches the gym server in the background once it has a PC to fall back to', () => {
    assert.match(source, /const startCloudWatch = \(offline: KioskOffline\): void => \{/);
    assert.match(source, /offline\.hubUrl === null/);
    assert.match(source, /fetch\(`\$\{window\.location\.origin\}\/up`/);
    assert.match(source, /window\.addEventListener\('offline', \(\) => markCloud\(false\)\)/);
    assert.match(source, /startCloudWatch\(payload\.offline\);/);
});

test('work only the server can do still skips the PC', () => {
    assert.match(requestSource, /const hubAllowed = offline\.hubUrl !== null && !options\.skipHub;/);
});

/*
 * requestJson, run for real against a server and a PC that only exist here.
 * The server was marked down more than cloudProbeIntervalMs ago, so the next
 * request is the one that finds out whether it is back.
 */
const kioskWithServerMarkedDown = ({ serverIsBack, serverTakesMs = 0 }) => {
    const slice = (from, to) => {
        const start = source.indexOf(from);
        const end = source.indexOf(to, start);
        assert.ok(start !== -1 && end > start, `${from} moved`);

        return source.slice(start, end);
    };

    const code = transformSync([
        slice('function createTimeoutSignal(', 'const screenTitle'),
        slice('const normalizeOffline = ', 'const normalizePayload = '),
        requestSource,
        'globalThis.api = { requestJson, markCloud };',
    ].join('\n'), { loader: 'ts' }).code;

    const server = 'https://gym.test/api/kiosk/token';
    const pc = 'https://pc.lan/api/kiosk/token';
    const received = { server: [], pc: [], up: 0 };
    let clock = 1_000_000;

    const context = vm.createContext({
        AbortController,
        Date: { now: () => clock },
        window: { setTimeout, clearTimeout, location: { origin: 'https://gym.test' } },
        getCsrfToken: () => 'csrf',
        readJson: async (response) => response.body,
        fetch: (url, init) => new Promise((resolve, reject) => {
            if (url === 'https://gym.test/up') {
                received.up += 1;

                return serverIsBack ? resolve({ status: 200 }) : reject(new TypeError('Failed to fetch'));
            }

            if (url.startsWith(pc)) {
                received.pc.push(init.method);

                return resolve({ status: 200, body: { success: true, from: 'pc' } });
            }

            if (!serverIsBack) {
                return reject(new TypeError('Failed to fetch'));
            }

            // The server has the request from here on, whether or not the
            // tablet is still waiting when the answer is ready.
            received.server.push(init.method);
            const answer = setTimeout(() => resolve({ status: 200, body: { success: true, from: 'server' } }), serverTakesMs);
            init.signal?.addEventListener('abort', () => {
                clearTimeout(answer);
                reject(new Error('aborted'));
            });
        }),
    });
    vm.runInContext(code, context);

    context.api.markCloud(false);
    clock += 6000;

    return {
        received,
        request: (path, body) => context.api.requestJson({
            apiBase: server,
            offline: { hubUrl: pc, probeTimeoutMs: 20, probeIntervalMs: 15000, cloudProbeIntervalMs: 5000 },
        }, path, body),
    };
};

test('a sign-in sent while the server is coming back, and answered slowly, is not sent to the PC as well', async () => {
    const kiosk = kioskWithServerMarkedDown({ serverIsBack: true, serverTakesMs: 150 });

    const data = await kiosk.request('/check-in/pin', { pin: '12345' });

    assert.equal(data.from, 'server');
    assert.deepEqual(kiosk.received.server, ['POST']);
    assert.deepEqual(kiosk.received.pc, [], 'the PC was not sent a sign-in the server already has');
});

test('a sign-in sent while the server is still down goes to the PC only', async () => {
    const kiosk = kioskWithServerMarkedDown({ serverIsBack: false });

    const data = await kiosk.request('/check-in/pin', { pin: '12345' });

    assert.equal(data.from, 'pc');
    assert.equal(kiosk.received.up, 1, 'the server was asked whether it is back');
    assert.deepEqual(kiosk.received.server, []);
    assert.deepEqual(kiosk.received.pc, ['POST']);
});

test('a read sent while the server is marked down still asks the server itself, then the PC', async () => {
    const kiosk = kioskWithServerMarkedDown({ serverIsBack: true, serverTakesMs: 150 });

    const data = await kiosk.request('/classes');

    assert.equal(data.from, 'pc');
    assert.deepEqual(kiosk.received.server, ['GET']);
    assert.deepEqual(kiosk.received.pc, ['GET']);
});
