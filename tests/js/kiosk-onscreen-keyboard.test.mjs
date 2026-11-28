import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const keyboard = readFileSync(new URL('../../resources/js/kiosk/keyboard.tsx', import.meta.url), 'utf8');
const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');
const shell = readFileSync(new URL('../../resources/views/kiosk/partials/react-shell.blade.php', import.meta.url), 'utf8');
// The kiosk rules moved out of app.css into the partials the kiosk-only
// stylesheet is built from; read those so this test does not care which
// partial a rule ended up in.
const css = ['kiosk-surface.css', 'foundation.css', 'app.css']
    .map((file) => readFileSync(new URL(`../../resources/css/${file}`, import.meta.url), 'utf8'))
    .join('\n');

test('Android\'s keyboard stays down on every kiosk field', () => {
  // Measured on the RK3566 terminal (WebView 128, Android 11): inputmode="none"
  // is honoured for type="text" and ignored for type="email" and type="tel", so
  // it alone left both keyboards on screen at once. readonly is what actually
  // holds the IME down, and it does not stop us writing the value ourselves.
  assert.match(keyboard, /inputMode: 'none' as const/);
  assert.match(keyboard, /readOnly: isTouchTerminal\(\)/);
  assert.match(keyboard, /\(pointer: coarse\)/);

  // readonly is our own mechanism now, so it must not disqualify a field from
  // the Next walk, and a caret nobody can place is not worth reading.
  assert.match(keyboard, /\.filter\(\(field\) => !field\.disabled && field\.getClientRects\(\)\.length > 0\)/);
  assert.match(keyboard, /if \(!field\.readOnly && supportsCaret\(field\)\)/);

  // The shared field components put it on, and they go on last so a
  // caller cannot pass inputMode and undo it.
  for (const component of ['const Field = ', 'const IconLabelField = ', 'const RegField = ']) {
    const start = kiosk.indexOf(component);
    assert.notEqual(start, -1, `${component} is gone`);
    const body = kiosk.slice(start, start + 1400);
    assert.match(body, /\{\.\.\.props\}\s*\n\s*\{\.\.\.kioskKeyboardField\(keyboard\)\}|\{\.\.\.inputProps\}\s*\n\s*\{\.\.\.kioskKeyboardField\(keyboard\)\}/);
  }

  // Every raw input/textarea in the kiosk app is either one of those shared
  // components or spreads the props itself. Add the spread when a new one
  // appears: data-kiosk-keyboard alone only tells the on-screen keyboard where
  // to attach, it does not hold the Android IME down.
  const fieldCount = kiosk.match(/<input\b|<textarea\b/g).length;
  assert.equal(fieldCount, 18);
  assert.equal(kiosk.match(/\{\.\.\.kioskKeyboardField\(/g).length, fieldCount);
});

test('the keyboard reserves its own height instead of covering the form', () => {
  assert.match(keyboard, /root\.style\.setProperty\('--kiosk-keyboard-height', `\$\{next\}px`\)/);
  assert.match(keyboard, /document\.body\.classList\.add\('kiosk-keyboard-open'\)/);
  assert.match(css, /body\.kiosk-keyboard-open #kiosk-react-root \{\s*padding-bottom: var\(--kiosk-keyboard-height, 0px\);/);

  // html and body are pinned by the kiosk layout, so the stage has to be the
  // scroller or the reserved space is unreachable.
  assert.match(shell, /class="kiosk-react-stage[^"]*overflow-y-auto/);
  // The registration shell must not become a competing scroll container.
  assert.match(kiosk, /kiosk-react-registration-shell[^"]*overflow-x-hidden/);
  assert.doesNotMatch(kiosk, /kiosk-react-registration-shell[^"]*\soverflow-hidden/);

  // A 100vh shell inside the (32px shorter) stage would drift under the finger.
  assert.match(css, /#kiosk-react-root \.kiosk-shell,\s*\n#kiosk-react-root \.kiosk-signin-shell \{\s*\n\s*min-height: 100%;/);
});

test('the field being typed into is pulled clear of the keys', () => {
  assert.match(keyboard, /const safeBottom = Math\.min\(scrollerBox\.bottom, window\.innerHeight - keyboardHeight\) - BOTTOM_GUTTER;/);
  // Instant, not smooth: the next key press must not race a scroll animation.
  assert.match(keyboard, /scroller\.scrollBy\(\{ top: delta \}\);/);
  assert.doesNotMatch(keyboard, /behavior: 'smooth'/);
});

test('the member can finish the form without reaching for a button', () => {
  // Next walks the fields; on the last one it reads Done and puts the keyboard
  // away, which is what uncovers the form's own action button.
  assert.match(keyboard, /const nextLabel = isLastField \? 'Done' : 'Next';/);
  assert.match(keyboard, /next\.focus\(\);\s*\n(\s*\/\/[^\n]*\n)*\s*openFor\(next\);/);
});

test('one keyboard serves the whole terminal', () => {
  // payload={current} since screen routing landed — the routed payload, which
  // is the boot payload until a screen switch replaces it. The switch-pending
  // guard sits between screen and keyboard so a mid-switch tap lands on it.
  assert.match(kiosk, /<KioskScreen key=\{navId\} payload=\{current\} \/>\s*\n\s*\{pending \? <ScreenSwitchOverlay \/> : null\}\s*\n\s*<KioskKeyboard \/>/);
  assert.equal(kiosk.match(/<KioskKeyboard \/>/g).length, 1);
});

test('a key lands on touch-down, like the PIN pad', () => {
  assert.match(keyboard, /onPointerDown=\{\(event\) => \{\s*\n(\s*\/\/[^\n]*\n)*\s*event\.preventDefault\(\);\s*\n\s*flashKey\(event\.currentTarget\);/);
  // pointerdown is also what resets both idle timers (the React countdown's
  // REGISTRATION_IDLE_EVENTS and the blade layout's reload timer), so typing
  // on a long form never gets cut off.
  assert.match(kiosk, /const REGISTRATION_IDLE_EVENTS = \['pointerdown'/);
});

test('the number pads carry what their fields actually need', () => {
  assert.match(keyboard, /layout === 'phone' \? char\('\+'\) : \{ action: 'clear', label: 'Clear', variant: 'modifier' \}/);
  // Email gets @ and the two domain endings rather than a symbols-page detour.
  assert.match(keyboard, /keys: \[char\('@'\), char\('\.'\), char\('\.com'\), char\('\.co\.uk'\)\]/);
});

test('fields that mix letters and digits get both on one face', () => {
  assert.match(keyboard, /const DIGIT_STRIP: KeyRow = \{ keys: '1234567890'\.split\(''\)\.map\(char\) \};/);
  assert.match(keyboard, /layout === 'alphanumeric' \? \[DIGIT_STRIP, \.\.\.LETTER_ROWS\] : LETTER_ROWS/);

  // Postcodes, house numbers, QR payloads, guest details and product codes.
  // Screens on the light shell spread the layout instead of passing it as a
  // prop, so both spellings count.
  assert.equal(kiosk.match(/keyboard="alphanumeric"|kioskKeyboardField\('alphanumeric'\)/g).length, 9);
  // Multi-line JSX puts the layout and the placeholder on separate lines, so
  // look at the whole element rather than one line of it.
  const elementAround = (anchor) => {
    const at = kiosk.indexOf(anchor);
    assert.notEqual(at, -1, `${anchor} is gone`);

    return kiosk.slice(kiosk.lastIndexOf('<', at), kiosk.indexOf('>', at) + 1);
  };

  for (const anchor of ['Address Line 1', 'Address Line 2']) {
    assert.match(elementAround(anchor), /keyboard="alphanumeric"|kioskKeyboardField\('alphanumeric'\)/, `${anchor} lost its keyboard layout`);
  }

  // The fields a barcode/QR wedge types into take 'scan' instead. readOnly —
  // what actually holds Android's IME down — swallows a wedge's characters
  // before they reach state, so a scan did nothing at all on a touch terminal.
  for (const anchor of ['Scan or type a barcode', 'Search products', 'Scan or enter QR code']) {
    assert.match(elementAround(anchor), /kioskKeyboardField\('scan'\)|keyboard="scan"/, `${anchor} must stay writable for a scanner`);
  }
  assert.match(keyboard, /layout === 'scan'/);
  // A scan field still opens the on-screen pad, it just is not readonly.
  assert.match(keyboard, /'data-kiosk-keyboard': 'alphanumeric',\n\s*autoComplete: 'off',/);
});

test('date fields keep the picker the OS draws for them', () => {
  // inputmode="none" does not suppress a date picker, so managing those fields
  // would stack our keyboard on top of one.
  assert.match(kiosk, /if \(type === 'date' \|\| type === 'datetime-local' \|\| type === 'month' \|\| type === 'time' \|\| type === 'week'\) return 'native';/);
  assert.match(keyboard, /layout === 'native'/);
});

test('the keyboard sits above the overlays that carry fields', () => {
  // QR entry is z-80 and photo capture z-85, both pinned to the body; a
  // keyboard below them is invisible on exactly the screens that need it.
  assert.match(css, /\.kiosk-kb \{\s*\n\s*position: fixed; left: 0; right: 0; bottom: 0; z-index: 88;/);
  assert.match(kiosk, /className="fixed inset-0 z-\[80\][^"]*"/);
  assert.match(kiosk, /className="fixed inset-0 z-\[85\]/);

  // "Are you still there?" has to win against it, and an inline z-50 cannot —
  // the stage is its own stacking context.
  assert.match(kiosk, /\? 'fixed inset-0 z-\[95\] flex items-center justify-center bg-slate-950\/80 backdrop-blur-md'/);
  assert.match(kiosk, /return fullPage \? <OverlayPortal>\{panel\}<\/OverlayPortal> : panel;/);
});

test('the whole field box takes a tap, not just the input inside it', () => {
  // The boxes are 56px tall with an icon and padding beside a ~20px input, so
  // as a div only 42% of what looked like the field actually focused it —
  // measured on the visitor form. As a label, anywhere in the box focuses the
  // control, with no JS.
  for (const shell of ['const IconLabelField = ', 'const IconLabelSelect = ']) {
    const start = kiosk.indexOf(shell);
    assert.notEqual(start, -1, `${shell} is gone`);
    const body = kiosk.slice(start, start + 1900);
    assert.match(body, /<label className="flex min-h-14 cursor-(text|pointer) items-center gap-3/);
  }

  // The caption above the box must not also be a label, or it competes for the
  // same control.
  assert.match(kiosk, /<span className="mb-2 block text-xs font-bold uppercase tracking-wider text-white\/50">\{label\}<\/span>/);
});

test('a locked registration step really is locked', () => {
  // The step greys out until the photo is captured, but the kiosk layout sets
  // input/select/textarea back to pointer-events:auto, so the fields inside a
  // "locked" section stayed clickable and typeable. Muting pointer events is
  // not a lock; disabling the controls is.
  for (const field of ['First name', 'Last name', 'Email address', 'Phone number']) {
    const line = kiosk.split('\n').find((l) => l.includes(`label="${field}"`) && l.includes('<RegField'));
    assert.ok(line, `${field} is gone`);
    assert.match(line, /disabled=\{detailsSectionLocked\}/);
  }

  // Gender, the terms tick and the fingerprint scan sit behind the same lock.
  const genderLine = kiosk.split('\n').find((l) => l.includes('label="Gender"') && l.includes('<RegSelect'));
  assert.ok(genderLine, 'Gender is gone');
  assert.match(genderLine, /disabled=\{detailsSectionLocked\}/);
  assert.match(kiosk, /role="checkbox"\s*\n\s*aria-checked=\{waiverAccepted\}\s*\n\s*disabled=\{detailsSectionLocked\}/);
  assert.match(kiosk, /disabled=\{busy \|\| locked\}/);

  const dobLine = kiosk.split('\n').find((l) => l.includes('<DobPicker'));
  assert.ok(dobLine, 'DobPicker is gone');
  assert.match(dobLine, /disabled=\{detailsSectionLocked\}/);
  // And the picker passes it down, or its three selects stay live.
  assert.equal(kiosk.match(/aria-label="(Day|Month|Year)" disabled=\{disabled\}/g).length, 3);
});
