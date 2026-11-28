import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const kioskCss = read('resources/css/kiosk.css');
const appCss = read('resources/css/app.css');
const surface = read('resources/css/kiosk-surface.css');
const foundation = read('resources/css/foundation.css');
const layout = read('resources/views/layouts/kiosk.blade.php');
const vite = read('vite.config.js');

test('the kiosk loads its own stylesheet, not the whole platform', () => {
  // Measured on the RK3566: every CSS file was a cache hit, so 640 KB of admin,
  // marketing, member-portal and monitoring rules was pure parse time on each
  // load. The kiosk entry builds to ~170 KB and renders identically.
  assert.match(layout, /@vite\(\['resources\/css\/kiosk\.css', 'resources\/js\/kiosk\/index\.tsx'\]\)/);
  // React is the only kiosk, so there is no second branch pulling app.css in.
  assert.doesNotMatch(layout, /resources\/css\/app\.css/);
  assert.match(vite, /'resources\/css\/kiosk\.css'/);
});

test('Tailwind only scans kiosk sources for the kiosk build', () => {
  // Without source(none) Tailwind re-detects all of resources/ and the utility
  // layer comes straight back.
  assert.match(kioskCss, /@import 'tailwindcss' source\(none\);/);
  for (const glob of [
    "@source '../js/kiosk/\\*\\*/\\*.\\{ts,tsx,js\\}';",
    "@source '../views/layouts/kiosk.blade.php';",
    "@source '../views/kiosk/\\*\\*/\\*.blade.php';",
  ]) {
    assert.match(kioskCss, new RegExp(glob));
  }
});

test('the kiosk rules live in one place, not two', () => {
  // Both entries import the same partials. If these are ever copied instead,
  // the kiosk and the rest of the platform drift apart silently.
  for (const css of [kioskCss, appCss]) {
    assert.match(css, /@import '\.\/foundation\.css';/);
    assert.match(css, /@import '\.\/kiosk-surface\.css';/);
  }

  // app.css must not still carry its own copy of what moved out.
  assert.doesNotMatch(appCss, /KIOSK SURFACE/);
  assert.doesNotMatch(appCss, /#kiosk-react-root \.kiosk-pressed/);
  assert.match(surface, /KIOSK SURFACE/);
  assert.match(surface, /#kiosk-react-root \.kiosk-pressed/);
  assert.match(foundation, /@theme \{/);
});

test('the layered and unlayered halves of the kiosk rules stay that way', () => {
  // Unlayered rules beat layered ones whatever the specificity, so the split
  // between these two blocks is load-bearing, not cosmetic.
  const layered = surface.indexOf('@layer components {');
  const unlayered = surface.indexOf('.kiosk-shell {');
  assert.notEqual(layered, -1);
  assert.notEqual(unlayered, -1);
  assert.ok(layered < unlayered, 'the layered block must come first');
});
