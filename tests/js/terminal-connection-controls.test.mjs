import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/settings/partials/terminal-licensing.blade.php', import.meta.url), 'utf8');
const script = view.match(/<script @cspNonce>([\s\S]*?)<\/script>/)[1]
    .replace('@json(session(\'success\'))', 'null')
    .replace('@json(route(\'settings.kiosk.links.app-activity\'))', '\'/settings/kiosk/links/app-activity\'');

function page({ clipboard, fallback = true } = {}) {
    const listeners = new Map();
    const feedback = [];
    const toasts = [];
    const input = { value: 'https://flexfitness.gyms.software/kiosk/example-terminal', focus() {}, select() {} };
    const button = { dataset: { kioskCopy: 'url' }, disabled: false };
    let fallbackCalls = 0;
    const context = vm.createContext({
        navigator: { clipboard },
        document: {
            addEventListener: (name, callback) => listeners.set(name, [...(listeners.get(name) ?? []), callback]),
            querySelectorAll: () => [],
            querySelector: () => null,
            getElementById: (id) => id === 'url' ? input : null,
            execCommand: (command) => { assert.equal(command, 'copy'); fallbackCalls++; return fallback; },
        },
    });
    vm.runInContext(script, context);
    context.showCopyFeedback = (target) => feedback.push(target);
    context.showKioskToast = (message) => toasts.push(message);
    return {
        input, button, feedback, toasts,
        fallbackCalls: () => fallbackCalls,
        copy: async () => { await context.copyKioskLink('url', button); await new Promise(setImmediate); },
        click: async () => {
            // Native inline onclick handlers do not run under our nonce-only CSP.
            // A click on the button's icon must still reach the registered handler.
            const event = { target: { closest: (selector) => selector === '[data-kiosk-copy]' ? button : null } };
            for (const listener of listeners.get('click') ?? []) await listener(event);
            await new Promise(setImmediate);
        },
    };
}

test('terminal address is a real link with the full URL available to open and select', () => {
    assert.ok(/<a\b[^>]*href="\{\{ \$primaryUrlValue \}\}"[^>]*>\{\{ \$primaryUrlValue \}\}<\/a>/.test(view), 'Render a link containing the full address');
    assert.ok(!view.includes('Str::limit($primaryUrlValue'), 'Do not discard part of the address on the server');
});

test('URL, secret and additional URL buttons work without inline event handlers', () => {
    assert.ok(!view.includes('onclick="copyKioskLink'), 'Inline click handlers are blocked by CSP');
    for (const variable of ['primaryUrlInputId', 'secretInputId', 'urlInputId']) {
        assert.ok(view.includes(`data-kiosk-copy="{{ $${variable} }}"`), `${variable} must have a CSP-safe copy control`);
    }
});

test('clicking the copy icon copies the complete URL under nonce-only CSP', async () => {
    const copied = [];
    const fixture = page({ clipboard: { writeText: async (value) => copied.push(value) } });
    await fixture.click();
    assert.deepEqual(copied, [fixture.input.value]);
    assert.deepEqual(fixture.feedback, [fixture.button]);
    assert.deepEqual(fixture.toasts, ['Copied to clipboard!']);
});

test('clipboard rejection uses the selection fallback', async () => {
    const fixture = page({ clipboard: { writeText: async () => { throw new Error('permission denied'); } } });
    await fixture.copy();
    assert.equal(fixture.fallbackCalls(), 1);
    assert.deepEqual(fixture.feedback, [fixture.button]);
});

test('browsers without the clipboard API can still copy', async () => {
    const fixture = page();
    await fixture.copy();
    assert.equal(fixture.fallbackCalls(), 1);
    assert.deepEqual(fixture.feedback, [fixture.button]);
});

test('failed copying does not falsely report success', async () => {
    const fixture = page({ fallback: false });
    await fixture.copy();
    assert.deepEqual(fixture.feedback, []);
    assert.equal(fixture.toasts.length, 1);
    assert.match(fixture.toasts[0], /Unable to copy/);
});

test('copy controls respect the disabled terminal state', async () => {
    const copied = [];
    const fixture = page({ clipboard: { writeText: async (value) => copied.push(value) } });
    fixture.button.disabled = true;
    await fixture.click();
    assert.deepEqual(copied, []);
});
