import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const layout = readFileSync(new URL('../../resources/views/layouts/kiosk.blade.php', import.meta.url), 'utf8');

test('an idle kiosk already on its home screen is left alone', () => {
  // Measured on the terminal: rebuilding the page costs 1.17s of blank screen.
  // Paying that to redraw the screen already on display just means the next
  // member waits for nothing.
  assert.match(layout, /if \(atKioskHome\(\)\) \{[\s\S]{0,220}?Date\.now\(\) - loadedAt >= STALE_PAGE_MS[\s\S]{0,120}?window\.location\.reload\(\);/);
  assert.match(layout, /const STALE_PAGE_MS = 30 \* 60 \* 1000;/);

  // Anywhere else, going home is the whole point — a half-filled form must not
  // greet the next person.
  assert.match(layout, /window\.location\.assign\(homeUrl \|\| window\.location\.href\);/);

  // Home is matched on path alone: the terminal may have been unlocked with a
  // ?secret= that the home route does not carry.
  assert.match(layout, /new URL\(homeUrl, window\.location\.href\)\.pathname === window\.location\.pathname/);
  assert.match(layout, /data-kiosk-home="\{\{ \$kioskHomeUrl \}\}"/);

  // React screens that run their own countdown still pre-empt all of this.
  assert.match(layout, /if \(!shouldContinue\) \{\s*return;\s*\}/);
});

test('React kiosk pages do not carry the legacy blades inline stylesheet', () => {
  // The blades that pushed onto these stacks are gone, so the stacks are too.
  // Being inline they were re-parsed on every load rather than cached — 58 KB
  // of it on the check-in screen.
  assert.doesNotMatch(layout, /@stack\('styles'\)/);
  assert.doesNotMatch(layout, /@stack\('scripts'\)/);
  // Nothing is left to switch between: the React shell is the only content.
  assert.doesNotMatch(layout, /\$kioskReactEnabled/);
  assert.match(layout, /@include\('kiosk\.partials\.react-shell'\)/);
});
