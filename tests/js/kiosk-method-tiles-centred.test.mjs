import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// The kiosk rules moved out of app.css into the partials the kiosk-only
// stylesheet is built from; read those so this test does not care which
// partial a rule ended up in.
const appCss = ['kiosk-surface.css', 'foundation.css', 'app.css']
    .map((file) => readFileSync(new URL(`../../resources/css/${file}`, import.meta.url), 'utf8'))
    .join('\n');
const kitCss = readFileSync(new URL('../../resources/design-system/ui_kits/kiosk/kiosk.css', import.meta.url), 'utf8');
const kioskSource = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

test('sign-in tiles centre themselves for any number of enabled methods', () => {
  for (const css of [appCss, kitCss]) {
    // A fixed four-column grid left-aligns three tiles and leaves a hole on the right.
    assert.doesNotMatch(css, /\.kiosk-grid[^}]*grid-template-columns: repeat\(4, 1fr\)/);
    assert.match(css, /\.kiosk-grid \{[^}]*display: flex;[^}]*flex-wrap: wrap;[^}]*justify-content: center;/s);
    assert.match(css, /\.kiosk-tile \{[^}]*flex: 1 1 9rem;[^}]*max-width: 17rem;/s);
    assert.match(css, /\.kiosk-tile \{ flex-basis: calc\(50% - 11px\); max-width: 22rem; \}/);
  }
});

test('the check-out and class screens pick a method with the same chips', () => {
  // These screens used to carry their own dark tile set. They sit on the
  // sign-in shell now, so the method picker is the shared chip toolbar and its
  // labels and icons come from the sign-in metadata rather than a second list.
  assert.match(kioskSource, /const ACCESS_METHOD_CHIPS = staticKioskMethodOrder\.map/);
  assert.match(kioskSource, /label: staticKioskMethodMeta\[id\]\.label/);
  assert.match(kioskSource, /Icon: staticKioskMethodMeta\[id\]\.Icon/);
  assert.doesNotMatch(kioskSource, /const MethodButtons = /);

  for (const css of [appCss, kitCss]) {
    assert.match(css, /\.kiosk-chip \{[^}]*border-radius: 999px;/s);
    assert.match(css, /\.kiosk-chip\[aria-pressed="true"\] \{[^}]*background: #006bff;/s);
  }
});
