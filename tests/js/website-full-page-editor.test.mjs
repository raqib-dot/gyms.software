import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/settings/website-media-studio.js', import.meta.url), 'utf8');

test('sandboxed full-page editor makes animated template content visible for editing', () => {
    const editor = vm.runInNewContext(`${source}\nwebsiteMediaStudio();`, {
        window: {}, document: { addEventListener() {} },
    });
    let injected;
    editor._fpeInjectStyles({
        getElementById: () => null,
        createElement: () => ({}),
        head: { appendChild: (style) => { injected = style; } },
    });

    assert.match(injected.textContent, /\[data-strength-reveal\][^{]*\{[^}]*opacity:\s*1\s*!important/);
    assert.match(injected.textContent, /\[data-reveal\][^{]*\{[^}]*transform:\s*none\s*!important/);
});

test('saving serializes a clean clone without changing the editing document', () => {
    const editor = vm.runInNewContext(`${source}\nwebsiteMediaStudio();`, {
        window: {}, document: { addEventListener() {} }, Event: class {},
    });
    const textarea = { value: '', dispatchEvent() {} };
    let removed = false;
    const clone = {
        querySelectorAll: () => [{ remove: () => { removed = true; } }],
        get outerHTML() { return removed ? '<html><body>Owner edit</body></html>' : '<html>editor styles</html>'; },
    };
    const original = { outerHTML: '<html>editor styles</html>', cloneNode: () => clone };
    editor.websiteEditorTextarea = () => textarea;
    editor._fpeDoc = () => ({ documentElement: original });
    editor._fpeSyncBack('home');
    assert.equal(textarea.value, '<!DOCTYPE html>\n<html><body>Owner edit</body></html>');
    assert.equal(original.outerHTML, '<html>editor styles</html>');
});

test('saved locale forms use the current visitor token and public URL only for the platform endpoint', () => {
    const runtime = readFileSync(new URL('../../resources/views/tenant/templates/partials/saved-page-runtime.blade.php', import.meta.url), 'utf8')
        .match(/<script[^>]*>([\s\S]*?)<\/script>/)[1]
        .replace("@json(route('locale.update', absolute: false))", '"/locale"')
        .replace('@json(csrf_token())', '"visitor-token"')
        .replace('@json(request()->getRequestUri())', '"/en"');
    const fields = () => ({ _token: { value: 'old-owner-token' }, redirect_to: { value: '/settings/website/default-source/home' } });
    const trusted = fields();
    const untrusted = fields();
    const form = (action, values) => ({ getAttribute: () => action, method: 'post', elements: { namedItem: (name) => values[name] } });
    vm.runInNewContext(runtime, { document: { querySelectorAll: (selector) => selector === '[data-language-switcher]'
        ? [{ form: form('/locale', trusted) }, { form: form('https://other.example/locale', untrusted) }]
        : [] } });
    assert.equal(trusted._token.value, 'visitor-token');
    assert.equal(trusted.redirect_to.value, '/en');
    assert.equal(untrusted._token.value, 'old-owner-token');
});
