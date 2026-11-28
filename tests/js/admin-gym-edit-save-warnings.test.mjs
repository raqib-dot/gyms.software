import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';

import { describeSaveResult, SAVED_MESSAGE } from '../../resources/js/admin-gym-edit/saveResult.js';

const page = readFileSync('resources/js/admin-gym-edit/index.jsx', 'utf8');
const css = readFileSync('resources/css/admin-gym-edit.css', 'utf8');

// AdminGymController::update answers 200 with `warnings` when the gym row
// saved but the sync to its hosting node or Cloudflare failed.

test('a save with no warnings says it saved', () => {
    for (const response of [undefined, null, {}, { warnings: [] }, { warnings: null }, { warnings: 'oops' }]) {
        assert.deepEqual(describeSaveResult(response), { tone: '', message: SAVED_MESSAGE });
    }
});

test('blank warnings do not turn a clean save into a warning', () => {
    assert.deepEqual(describeSaveResult({ warnings: ['', '   ', null] }), { tone: '', message: SAVED_MESSAGE });
});

test('every warning is shown, not just the first', () => {
    assert.deepEqual(
        describeSaveResult({ warnings: [' The hosting node did not answer. ', '', 'Cloudflare refused the hostname.'] }),
        {
            tone: 'warning',
            message: 'Gym saved with warnings. The hosting node did not answer. Cloudflare refused the hostname.',
        },
    );
});

test('the save handler shows what the helper returns', () => {
    const start = page.indexOf('const handleSubmit = async (event) => {');
    assert.notEqual(start, -1, 'handleSubmit should exist');
    const handleSubmit = page.slice(start, page.indexOf('const cancelEdit = () => {', start));

    assert.match(handleSubmit, /describeSaveResult\(response\)/);
    assert.match(handleSubmit, /setStatusTone\(result\.tone\)/);
    assert.match(handleSubmit, /setStatusMessage\(result\.message\)/);
});

test('a warning toast and status message have their own style', () => {
    assert.match(css, /\.age-toast\.is-warning\s*\{[^}]*--age-amber/, 'A warning toast needs an amber edge');
    assert.match(css, /\.age-status-message\.is-warning\s*\{[^}]*--age-amber-text/, 'Warning text needs the darker amber');
    assert.match(page, /className=\{`age-status-message\$\{statusTone \? ` is-\$\{statusTone\}` : ''\}`\}/);
});
