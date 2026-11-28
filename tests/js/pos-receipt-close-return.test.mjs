import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/pos/receipt.blade.php', import.meta.url), 'utf8');
const inlineScripts = [...blade.matchAll(/<script @cspNonce>([\s\S]*?)<\/script>/g)].map((match) => match[1]);

// Runs the receipt page's inline script the way a browser would, presses Close
// in a tab that cannot close itself, and returns the address the page ends up
// on (resolved the way window.location.replace resolves it).
function pressClose({ href, referrer = '', historyLength = 1 }) {
    assert.equal(inlineScripts.length, 1, 'expected one inline script on the receipt page');

    const page = new URL(href);
    const handlers = {};
    let replacedWith = null;

    const sandbox = {
        URL,
        URLSearchParams,
        closed: false,
        close() {},
        history: { length: historyLength, back() {} },
        setTimeout: (callback) => callback(),
        location: {
            href: page.href,
            origin: page.origin,
            pathname: page.pathname,
            search: page.search,
            hash: page.hash,
            replace(target) {
                replacedWith = target;
            },
        },
        document: {
            referrer,
            querySelector: (selector) => ({
                addEventListener: (event, handler) => {
                    handlers[selector] = handler;
                },
            }),
        },
    };
    sandbox.window = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(inlineScripts[0], sandbox);

    handlers['[data-receipt-close]']();
    assert.notEqual(replacedWith, null, 'Close never navigated');

    return new URL(replacedWith, page.href);
}

const receipt = 'https://flex.gyms.software/pos/sales/123/receipt';

test('Close keeps staff on the gym site when return_to hides another host behind a dot segment', () => {
    for (const returnTo of ['/.//evil.example/login', 'https://flex.gyms.software//evil.example/login', '/..//evil.example/login']) {
        const landed = pressClose({ href: `${receipt}?return_to=${encodeURIComponent(returnTo)}` });

        assert.equal(landed.origin, 'https://flex.gyms.software', `return_to=${returnTo} left the gym site for ${landed.href}`);
    }
});

test('Close keeps staff on the gym site when return_url or a stuck back navigation is used', () => {
    const viaReturnUrl = pressClose({ href: `${receipt}?return_url=${encodeURIComponent('/.//evil.example/login')}` });
    assert.equal(viaReturnUrl.origin, 'https://flex.gyms.software');

    const viaHistory = pressClose({ href: `${receipt}?return_to=${encodeURIComponent('/.//evil.example/login')}`, historyLength: 3 });
    assert.equal(viaHistory.origin, 'https://flex.gyms.software');
});

test('Close keeps staff on the gym site when the referring page path starts with two slashes', () => {
    const landed = pressClose({ href: receipt, referrer: 'https://flex.gyms.software//evil.example/login' });

    assert.equal(landed.origin, 'https://flex.gyms.software');
});

test('Close still goes to a same-site return_to, the referring page, the kiosk till or the dashboard', () => {
    assert.equal(
        pressClose({ href: `${receipt}?return_to=${encodeURIComponent('/pos/orders?page=2#latest')}` }).href,
        'https://flex.gyms.software/pos/orders?page=2#latest',
    );
    assert.equal(
        pressClose({ href: receipt, referrer: 'https://flex.gyms.software/pos/orders?page=2' }).href,
        'https://flex.gyms.software/pos/orders?page=2',
    );
    assert.equal(
        pressClose({ href: 'https://flex.gyms.software/kiosk/abc123/pos/transactions/9/receipt' }).href,
        'https://flex.gyms.software/kiosk/abc123/pos',
    );
    assert.equal(pressClose({ href: receipt }).href, 'https://flex.gyms.software/dashboard');
    assert.equal(
        pressClose({ href: `${receipt}?return_to=${encodeURIComponent('https://evil.example/login')}` }).href,
        'https://flex.gyms.software/dashboard',
    );
});
