import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/components/google-analytics.blade.php', import.meta.url), 'utf8');
const inlineScripts = [...blade.matchAll(/<script @cspNonce>([\s\S]*?)<\/script>/g)].map((match) => match[1]);

// Runs the inline gtag bootstrap the way a browser would (window is the global)
// and returns the arguments of its gtag('config', …) call.
function runTag({ href, referrer = '' }) {
    assert.equal(inlineScripts.length, 1, 'expected one inline bootstrap script in the tag component');

    const sandbox = { URL, URLSearchParams, Date, location: { href }, document: { referrer } };
    sandbox.window = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(inlineScripts[0].replace('@json($googleAnalyticsId)', '"G-TEST12345"'), sandbox);

    const calls = sandbox.dataLayer.map((entry) => JSON.parse(JSON.stringify(Array.from(entry))));
    const config = calls.find((call) => call[0] === 'config');
    assert.ok(config, 'the tag never called gtag config');

    return config;
}

test('the tag reports page URLs without hand-off tokens but keeps campaign parameters', () => {
    const [, measurementId, config] = runTag({
        href: 'https://flex.gyms.software/memberships/checkout?handoff=secret-token&retry_intent=abc&plan=4&utm_source=newsletter&utm_campaign=spring_offer&gclid=xyz',
    });

    assert.equal(measurementId, 'G-TEST12345');
    assert.equal(
        config.page_location,
        'https://flex.gyms.software/memberships/checkout?utm_source=newsletter&utm_campaign=spring_offer&gclid=xyz',
    );
    assert.equal('page_referrer' in config, false);
});

test('the tag strips query strings from the referrer too', () => {
    const [, , config] = runTag({
        href: 'https://flex.gyms.software/',
        referrer: 'https://flex.gyms.software/memberships/checkout/return?intent=0f5e7c2a-uuid',
    });

    assert.equal(config.page_location, 'https://flex.gyms.software/');
    assert.equal(config.page_referrer, 'https://flex.gyms.software/memberships/checkout/return');
});
