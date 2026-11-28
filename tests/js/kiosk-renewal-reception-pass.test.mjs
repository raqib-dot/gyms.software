import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');

const panelStart = kiosk.indexOf('const payAtReceptionEnabled = gymTakesPaymentAtReception && hasReceptionPass;');
const panelSource = kiosk.slice(Math.max(0, panelStart - 1200), kiosk.indexOf('kiosk-renewal-plans-head', panelStart));

test('pay at reception is only offered with the pass the server issued', () => {
  // The server refuses a reception handoff without the renewal pass. A card
  // sign-in with a typed or printed member number gets no pass, so the
  // button always failed with "Please sign in again".
  assert.notEqual(panelStart, -1);
  assert.match(panelSource, /const hasReceptionPass = typeof renewal\.renewal_token === 'string' && renewal\.renewal_token !== '';/);
  assert.match(panelSource, /const seeReceptionToPay = gymTakesPaymentAtReception && !hasReceptionPass;/);
});

test('without the pass the member is told to see reception instead', () => {
  assert.match(panelSource, /\{seeReceptionToPay \? \(/);
  assert.match(panelSource, /Or see reception to pay\./);
  // Cash-only gyms have no other button, so the one they had becomes the line.
  assert.match(panelSource, /payAtReceptionEnabled \? \(\s*<button type="button" className="kiosk-renewal-pay" onClick=\{payAtReception\}/);
  assert.match(panelSource, /Please see reception to pay\./);
});
