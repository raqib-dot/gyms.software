import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');
// The kiosk rules moved out of app.css into the partials the kiosk-only
// stylesheet is built from; read those so this test does not care which
// partial a rule ended up in.
const appCss = ['kiosk-surface.css', 'foundation.css', 'app.css']
    .map((file) => readFileSync(new URL(`../../resources/css/${file}`, import.meta.url), 'utf8'))
    .join('\n');
const kitCss = readFileSync(new URL('../../resources/design-system/ui_kits/kiosk/kiosk.css', import.meta.url), 'utf8');

const overlaySource = () => {
  const start = source.indexOf('const PinEntryOverlay = ({');
  assert.notEqual(start, -1);

  return source.slice(start, source.indexOf('const QrEntryOverlay', start));
};

test('the PIN screen is the light card from the sign-in mockup', () => {
  const overlay = overlaySource();

  assert.match(overlay, /className="kiosk-pin-overlay"/);
  assert.match(overlay, /className="kiosk-pin-card"/);
  // The eyebrow is a prop now — the sign-out door runs the same keypad and
  // says "Secure sign out" — but check-in remains the default.
  assert.match(overlay, /<LockKeyhole className="h-4 w-4" aria-hidden="true" \/>\s*\{eyebrow\}/);
  assert.match(overlay, /eyebrow = 'Secure check-in',/);
  assert.match(overlay, /className="kiosk-pin-heading">Enter your PIN<\/h2>/);
  assert.match(overlay, /className="kiosk-pin-lede">Enter your \{PIN_LENGTH\}-digit PIN to continue<\/p>/);
  assert.match(overlay, /<PinDots filled=\{entered\.length\} \/>/);
  assert.match(overlay, /<PinKeypad onPress=\{applyKey\} \/>/);
  assert.match(overlay, /<PinAssurances \/>/);

  // The countdown and the close control keep their corner, on light chrome.
  assert.match(overlay, /className="kiosk-pin-tools"/);
  assert.match(overlay, /<CircularCountdown tone="light"/);
  assert.match(overlay, /aria-label="Close PIN keypad"/);
  assert.match(overlay, /className="kiosk-pin-close"/);
  assert.match(source, /const CircularCountdown = \(\{ totalSeconds, remainingMs, tone = 'dark' \}/);
});

test('the keypad is the mockup layout: digits, a red clear and a backspace', () => {
  assert.match(source, /const PIN_KEYPAD_KEYS = \['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'delete'\];/);

  const start = source.indexOf('const PinKeypad = React.memo(({');
  const keypad = source.slice(start, source.indexOf('PinKeypad.displayName', start));
  assert.match(keypad, /className="kiosk-pin-keys"|'kiosk-pin-keys'/);
  assert.match(keypad, /is-clear/);
  assert.match(keypad, /is-delete/);
  assert.match(keypad, /digit === 'clear' \? 'C' : digit === 'delete' \? <Delete/);

  for (const css of [appCss, kitCss]) {
    assert.match(css, /\.kiosk-pin-key\.is-clear \{ color: #ef4444;/);
    assert.match(css, /\.kiosk-pin-keys \{[^}]*grid-template-columns: repeat\(3, minmax\(0, 1fr\)\);/s);
  }
});

test('one bead per digit of the PIN members actually hold', () => {
  assert.match(source, /const PIN_LENGTH = 5;/);

  const start = source.indexOf('const PinDots = React.memo(({');
  const dots = source.slice(start, source.indexOf('PinDots.displayName', start));
  assert.notEqual(start, -1);
  assert.match(dots, /Array\.from\(\{ length: PIN_LENGTH \}\)/);
  assert.match(dots, /index < filled \? 'kiosk-pin-bead is-filled' : 'kiosk-pin-bead'/);
});

test('the footer carries the three reassurances from the mockup', () => {
  const start = source.indexOf('const PIN_ASSURANCES = [');
  const assurances = source.slice(start, source.indexOf('PinAssurances.displayName', start));

  assert.notEqual(start, -1);
  assert.match(assurances, /\{ Icon: ShieldCheck, title: 'Secure & Private', detail: 'Your data is protected' \}/);
  assert.match(assurances, /\{ Icon: Zap, title: 'Quick Access', detail: 'Check in in seconds' \}/);
  assert.match(assurances, /\{ Icon: HelpCircle, title: 'Need Help\?', detail: 'Ask our staff' \}/);
  assert.match(assurances, /className="kiosk-pin-assurance"/);
});

test('the last digit signs the member in — no button to hunt for', () => {
  const overlay = overlaySource();

  assert.match(overlay, /const submitEntered = useCallback\(\(\) => \{/);
  assert.match(overlay, /if \(enteredPin\.length !== PIN_LENGTH \|\| submittedRef\.current === enteredPin\) \{\s*return;\s*\}/);
  assert.match(overlay, /submittedRef\.current = enteredPin;/);
  assert.match(overlay, /inFlightRef\.current = true;/);
  assert.match(overlay, /onSubmitRef\.current\(enteredPin\);/);
  assert.match(overlay, /if \(nextPin\.length < PIN_LENGTH\) \{\s*submittedRef\.current = '';\s*return;\s*\}\s*\/\/[^\n]*\n\s*submitEntered\(\);/);

  // The screen no longer waits a render to notice a full PIN.
  assert.doesNotMatch(source, /Checking automatically/);
  assert.doesNotMatch(source, /lastAutoSubmittedPinRef/);
});

test('a press never waits on React', () => {
  const overlay = overlaySource();

  // Stable handler identity, so the memoised pad renders once for the session.
  assert.match(source, /const PinKeypad = React\.memo\(\(\{/);
  assert.match(source, /const PinDots = React\.memo\(\(\{/);
  assert.match(source, /const PinAssurances = React\.memo\(\(\) =>/);
  assert.match(overlay, /const applyKey = useCallback\(\(action: PinPadAction, digit = ''\) => \{/);
  assert.match(overlay, /\}, \[submitEntered\]\);/);
  assert.match(overlay, /onSubmitRef\.current = onSubmit;/);
  assert.match(overlay, /onChangeRef\.current = onChange;/);

  // Digits paint from a ref-backed local value; the screen only hears the PIN
  // that is being submitted.
  assert.match(overlay, /enteredRef\.current = nextPin;/);
  assert.match(overlay, /setEntered\(nextPin\);/);
  assert.match(overlay, /onChangeRef\.current\(enteredPin\);/);

  // The pressed state is written straight to the node.
  assert.match(source, /key\.classList\.add\('is-pressed'\);/);
  assert.match(source, /key\.classList\.remove\('is-pressed'\)/);

  // Presses are ignored only while a check-in is actually running.
  assert.match(overlay, /if \(busyRef\.current \|\| inFlightRef\.current\) \{/);

  for (const css of [appCss, kitCss]) {
    assert.match(css, /\.kiosk-pin-key \{[^}]*touch-action: manipulation;/s);
    assert.match(css, /\.kiosk-pin-key \{[^}]*-webkit-tap-highlight-color: transparent;/s);
    assert.match(css, /\.kiosk-pin-key:active,\s*\.kiosk-pin-key\.is-pressed \{ transform: scale\(0\.96\);/);
    assert.match(css, /\.kiosk-pin-key \{[^}]*transition: transform 60ms ease, background-color 60ms linear;/s);
  }
});

test('the inline pad matches the light panel it now sits on', () => {
  const start = source.indexOf('const PinPad = ({ value, onChange }');
  const pinPad = source.slice(start, source.indexOf('const PinEntryOverlay = ({', start));

  assert.notEqual(start, -1);
  // Check-out and class booking moved onto the sign-in shell, so the inline pad
  // takes the light tone. The dark tone belongs to PinEntryOverlay alone, which
  // floats over a dimmed screen.
  assert.match(pinPad, /<PinDots filled=\{value\.length\} \/>/);
  assert.match(pinPad, /<PinKeypad onPress=\{press\} \/>/);
  assert.doesNotMatch(pinPad, /tone="dark"/);

  for (const css of [appCss, kitCss]) {
    assert.match(css, /\.kiosk-pin-keys\.is-dark \.kiosk-pin-key \{/);
    assert.match(css, /\.kiosk-pin-beads\.is-dark \.kiosk-pin-bead \{/);
  }
});

test('a PIN check that never answers cannot freeze the pad', () => {
  assert.match(source, /const PIN_VERIFY_TIMEOUT_MS = 12000;/);
  assert.match(source, /timeoutMs: isFingerprintSubmit\s*\n\s*\? FINGERPRINT_VERIFY_TIMEOUT_MS\s*\n\s*: isPinSubmit\s*\n\s*\? PIN_VERIFY_TIMEOUT_MS/);
  assert.match(source, /timeoutMessage: isPinSubmit\s*\n\s*\? 'That took too long\. Please try your PIN again\.'/);
  assert.match(source, /throw new Error\(options\.timeoutMessage \|\| 'Fingerprint check timed out\. Please try again\.'\);/);

  const start = source.indexOf('const PinEntryOverlay = ({');
  const overlay = source.slice(start, source.indexOf('const QrEntryOverlay', start));
  assert.match(overlay, /submittedRef\.current = '';\s*inFlightRef\.current = false;/);
});
