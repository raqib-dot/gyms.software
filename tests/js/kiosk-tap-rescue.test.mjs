import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');
// The kiosk rules moved out of app.css into the partials the kiosk-only
// stylesheet is built from; read those so this test does not care which
// partial a rule ended up in.
const css = ['kiosk-surface.css', 'foundation.css', 'app.css']
    .map((file) => readFileSync(new URL(`../../resources/css/${file}`, import.meta.url), 'utf8'))
    .join('\n');

test('a press that drifts still counts as a press', () => {
  // The browser calls a tap that moves a few pixels a scroll and never fires
  // the click. On a wall-mounted panel people press at an angle and roll their
  // finger, so presses went missing everywhere except the PIN pad — the one
  // part of the kiosk that acts on pointerdown.
  assert.match(kiosk, /const TAP_SLOP_PX = 24;/);
  assert.match(kiosk, /Math\.hypot\(event\.clientX - startX, event\.clientY - startY\) > TAP_SLOP_PX/);
  assert.match(kiosk, /const useKioskTapRescue = \(\): void =>/);
  assert.match(kiosk, /useKioskTapRescue\(\);/);
});

test('the rescue never doubles up a click the browser did deliver', () => {
  // A second click on a registration form is a second member. The flag is set
  // around our own synchronous click() call, so it identifies exactly our event
  // — isTrusted would also match anything else in the app calling .click().
  assert.match(kiosk, /sendingRescue = true;\s*\n\s*target\.click\(\);\s*\n\s*sendingRescue = false;/);
  assert.match(kiosk, /if \(sendingRescue\) \{\s*\n\s*return; \/\/ Ours\. Let it run\./);
  assert.doesNotMatch(kiosk, /!event\.isTrusted/);

  // And a real click arriving late, after we already sent ours, is dropped.
  assert.match(kiosk, /if \(target === rescued\) \{\s*\n\s*event\.preventDefault\(\);\s*\n\s*event\.stopImmediatePropagation\(\);/);
});

test('nothing paints a press it cannot act on', () => {
  // A disabled button that flashes reads as "registered" when nothing happened.
  assert.match(kiosk, /const inert = \(pressable as HTMLButtonElement\)\.disabled === true/);
  assert.match(kiosk, /pressable\.getAttribute\('aria-disabled'\) === 'true'/);

  // The PIN pad and the on-screen keyboard already act on pointerdown and paint
  // their own press; rescuing them would type twice.
  assert.match(kiosk, /const SELF_HANDLED_KEYS = '\.kiosk-pin-key, \.kiosk-kb-key, \.kiosk-kb-hide';/);
  assert.match(kiosk, /pressable\.matches\(SELF_HANDLED_KEYS\)/);
});

test('the press shows up before React could have rendered it', () => {
  assert.match(kiosk, /target\.classList\.add\('kiosk-pressed'\)/);
  assert.match(kiosk, /pressed\?\.classList\.remove\('kiosk-pressed'\)/);
  assert.match(css, /#kiosk-react-root \.kiosk-pressed \{/);
});
