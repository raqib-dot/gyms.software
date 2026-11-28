import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';

const page = readFileSync('resources/js/admin-gym-edit/index.jsx', 'utf8');

test('the billing panel has a skip billing button instead of the private trial controls', () => {
    assert.match(page, /<span>Skip Billing<\/span>/, 'The billing panel should render a Skip Billing button');
    assert.doesNotMatch(page, /private_trial/, 'No private trial form state should remain');
    assert.doesNotMatch(page, /privateTrial/, 'No private trial payload reads should remain');
});

test('skip billing goes through the confirm dialog before posting', () => {
    assert.match(
        page,
        /onSkipBilling=\{\(\) => setConfirmType\('skip-billing'\)\}/,
        'The button must open the confirm dialog, not post directly',
    );
    assert.match(
        page,
        /const confirmSkipBilling = \(\) => \{\s*document\.getElementById\('admin-gym-skip-billing-form'\)\?\.submit\(\)/,
        'Confirming the dialog submits the hidden skip-billing form',
    );
});

test('the hidden skip billing form posts to the skip billing route', () => {
    assert.match(
        page,
        /<form id="admin-gym-skip-billing-form" action=\{routes\?\.skipBilling \|\| '#'\} method="POST" hidden>/,
        'The hidden form must target routes.skipBilling',
    );
});

test('a stop skip billing button replaces skip while a skip is active', () => {
    assert.match(
        page,
        /\{billingSkippedAt \? \(\s*<button type="button" className="age-button" onClick=\{onStopSkipBilling\}>/,
        'The stop button must render only while billing is skipped',
    );
    assert.match(page, /<span>Stop Skip Billing<\/span>/, 'The stop button needs its label');
    assert.match(
        page,
        /onStopSkipBilling=\{\(\) => setConfirmType\('stop-skip-billing'\)\}/,
        'The stop button must open the confirm dialog, not post directly',
    );
});

test('the hidden stop form sends a DELETE to the stop route', () => {
    assert.match(
        page,
        /<form id="admin-gym-stop-skip-billing-form" action=\{routes\?\.stopSkipBilling \|\| '#'\} method="POST" hidden>[\s\S]{0,200}name="_method" value="DELETE"/,
        'The hidden stop form must target routes.stopSkipBilling with a DELETE method override',
    );
    assert.match(
        page,
        /const confirmStopSkipBilling = \(\) => \{\s*document\.getElementById\('admin-gym-stop-skip-billing-form'\)\?\.submit\(\)/,
        'Confirming the dialog submits the hidden stop form',
    );
});
