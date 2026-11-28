import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');
const controller = read('app/Http/Controllers/KioskController.php');
const routes = read('routes/web.php');
const settings = read('app/Http/Controllers/SettingsController.php');

test('a screen change no longer rebuilds the whole application', () => {
  // Measured on the terminal: a page load is 565ms of server time and then
  // 780ms of React starting up before the first pixel. Every screen already
  // lives in this bundle, so switching only needs the next payload.
  assert.match(kiosk, /const useKioskScreenRouting = \(initial: KioskPayload\): \{ payload: KioskPayload; pending: boolean; navId: number \} =>/);
  assert.match(kiosk, /const \{ payload: current, pending, navId \} = useKioskScreenRouting\(payload\);/);
  // Keyed per navigation: an in-place switch must mount the screen fresh —
  // the clean slate a real page load gave timers, overlays and typed PINs —
  // while a quiet revalidation (no navId bump) only freshens props.
  assert.match(kiosk, /<KioskScreen key=\{navId\} payload=\{current\} \/>/);
  assert.match(kiosk, /setNavId\(\(id\) => id \+ 1\);/);

  // These switch in place; POS and classes stay real loads.
  assert.match(kiosk, /'': 'check-in',/);
  assert.match(kiosk, /'\/registration': 'registration',/);
  assert.match(kiosk, /'\/register': 'member-registration',/);
  assert.match(kiosk, /'\/register\/guest': 'guest-registration',/);
  assert.match(kiosk, /'\/checkout': 'check-out',/);
  assert.match(kiosk, /'\/feedback': 'feedback',/);
});

test('it is off unless the terminal opts in, and never strands a member', () => {
  assert.match(kiosk, /const enabled = Boolean\(\(initial\.settings as AnyRecord \| undefined\)\?\.spa_navigation\);/);
  // Any failure falls back to the ordinary page load, carrying the LATEST
  // queued request — and once a real load is in flight, nothing paints under
  // it (pushState does not cancel a provisional navigation).
  assert.match(kiosk, /\.catch\(\(\) => \{ fallBackTo\(href\); \}\)/);
  assert.match(kiosk, /window\.location\.assign\(queuedHref \?\? href\)/);
  assert.match(kiosk, /if \(next !== null && !fallingBack\)/);
  // A stalled fetch must reject into that fallback, not hold the terminal
  // under the tap-absorbing overlay until the browser gives up on its own.
  assert.match(kiosk, /AbortSignal\.timeout\(SCREEN_FETCH_TIMEOUT_MS\)/);

  // Rolled out per terminal, defaulting off.
  assert.match(settings, /'spa_navigation' => \['boolean'\],/);
  assert.match(settings, /'spa_navigation' => \(bool\) \(\$validated\['spa_navigation'\] \?\? \(\$defaults\['spa_navigation'\] \?\? false\)\),/);
  assert.match(settings, /'spa_navigation' => \(bool\) data_get\(\$legacy, 'spa_navigation', false\),/);
});

test('a tap paints from memory rather than waiting on the server', () => {
  // Prefetching the reachable screens is what turned an 829ms switch into 51ms.
  assert.match(kiosk, /const cacheRef = useRef\(new Map<string, KioskPayload>\(/);
  assert.match(kiosk, /kioskWarmTargets\(initial, token\)\.filter/);
  // Painted from cache, then quietly refreshed.
  assert.match(kiosk, /paint\(cached, target, push\);/);
});

test('the warm pass fills the exact keys a register tap looks up', () => {
  // The cache key is screen + query string, and every register entry point
  // navigates WITH a query string (?from=checkin, &type=guest). Warming bare
  // screen names filled keys no tap ever asked for, so the first tap of
  // Register always paid the full server round trip it was meant to hide.
  assert.match(kiosk, /const kioskWarmTargets = \(payload: KioskPayload, token: string\)/);
  assert.match(kiosk, /routes\.registrationFromCheckIn \|\| routes\.registration/);
  assert.match(kiosk, /withQueryParam\(guest, 'type', 'guest'\),/);
  assert.match(kiosk, /withQueryParam\(guest, 'type', 'visitor'\),/);
  // Home is warmed first, for terminals that boot on a register screen; on a
  // sign-in boot the seeded key makes the filter skip it.
  assert.match(kiosk, /routes\.home \|\| routes\.checkIn,\s*\n\s*registration,/);
});

test('a miss shows a pending guard and a second tap cannot force a reload', () => {
  // On a cache miss the screen used to sit frozen with no feedback, and the
  // impatient second tap fell through to a native navigation — a full ~1.3s
  // reload. Now the miss paints a guard overlay, and a navigation requested
  // mid-switch is queued rather than dropped: dropping was fine for a
  // double-tap but let an idle-return timer be swallowed, parking the
  // terminal on a register form with the blade backstop suppressed.
  assert.match(kiosk, /setPending\(true\);/);
  assert.match(kiosk, /\{pending \? <ScreenSwitchOverlay \/> : null\}/);
  assert.match(kiosk, /if \(busyRef\.current\) \{\s+queuedHref = href;\s+return true;\s+\}/);
  assert.match(kiosk, /\.finally\(\(\) => \{ busyRef\.current = false; drainQueued\(\); \}\)/);
});

test('going home paints now and refreshes the counts a beat later', () => {
  // The sign-in screen used to be exempt from the cache so its checked-in
  // count was always fresh — which meant every return home from Register
  // waited on the server under the pending overlay. Now it is cached like
  // every other screen and the quiet revalidation keeps the count honest.
  assert.doesNotMatch(kiosk, /SPA_ALWAYS_FRESH/);
  assert.match(kiosk, /const cacheRef = useRef\(new Map<string, KioskPayload>\(\[\[initialKey, initial\]\]\)\);/);
  // A revalidation that resolves after the member moved on repaints nothing,
  // keyed on the navigation so query-string variants cannot cross paint.
  assert.match(kiosk, /setPayload\(\(live\) => \(liveKeyRef\.current === key \? fresh : live\)\)/);
  // The footer counts follow the revalidated payload in, or the fast paint
  // would leave stale numbers on screen.
  assert.match(kiosk, /\}, \[payload\]\);\s*\n\s*const submitInFlightRef/);
});

test('every return home switches in place instead of reloading the page', () => {
  // Done-screen timers, idle returns, desk hold, duplicate fingerprints and
  // cancel buttons all sent the member home with window.location — a full
  // ~1.3s teardown and reload. They all go through kioskGo now, which
  // switches in place and only falls back to a real load when it must.
  assert.doesNotMatch(kiosk, /window\.location\.assign\(homeUrl\)/);
  assert.doesNotMatch(kiosk, /window\.location\.assign\(registrationHomeUrl\)/);
  assert.doesNotMatch(kiosk, /window\.location\.href = homeUrl/);
  assert.match(kiosk, /kioskGo\(homeUrl\)/);
  assert.match(kiosk, /kioskGo\(registrationHomeUrl\)/);
});

test('the sign-in counts are somewhere the app actually reads', () => {
  // normalizePayload keeps a known set of top-level keys, so occupancy written
  // at the payload root was dropped on the way in and the screen showed zeros.
  // The reader looks under data.
  assert.match(kiosk, /payload\.data\?\.occupancy\?\.busy/);
  const overrides = controller.slice(controller.indexOf('kioskScreenOverrides(string $screen'));
  const checkIn = overrides.slice(overrides.indexOf("if ($screen === 'check-in')"), overrides.indexOf("if ($screen === 'registration')"));
  assert.match(checkIn, /'data' => \[/);
  assert.ok(checkIn.indexOf("'data' => [") < checkIn.indexOf("'occupancy' => ["), 'occupancy must sit under data');
});

test('the page and the endpoint build the payload the same way', () => {
  // If these ever diverge a screen renders differently depending on how it was
  // reached, which is the sort of bug nobody reproduces.
  assert.match(controller, /protected function kioskScreenOverrides\(string \$screen, Gym \$gym, Request \$request\): array/);
  assert.equal(controller.match(/\$this->kioskScreenOverrides\('/g).length, 5);
  assert.match(controller, /public function screenPayload\(Request \$request, string \$token, string \$screen\): JsonResponse/);
  assert.match(controller, /protected const SPA_SCREENS = \['check-in', 'registration', 'guest-registration', 'member-registration', 'check-out', 'feedback'\];/);
  assert.match(routes, /Route::get\('\/\{token\}\/screen\/\{screen\}', \[KioskController::class, 'screenPayload'\]\)->name\('screen\.payload'\);/);
});

test('screens that move the member on with a URL still switch in place', () => {
  // The sign-in Register tile is a button calling location.assign, which the
  // link interception cannot see.
  assert.match(kiosk, /const kioskGo = \(href: string\): void =>/);
  assert.match(kiosk, /onClick=\{\(\) => kioskGo\(registrationUrl\)\}/);
  assert.match(kiosk, /const navigateTo = \(href: string\): boolean =>/);
  assert.match(kiosk, /spaNavigate = navigateTo;/);
  // Cleared on unmount so a stale closure cannot swallow a navigation.
  assert.match(kiosk, /spaNavigate = null;/);
});

test('the payload work is not done twice on a page that also renders it', () => {
  // The page controllers still build blade variables, so without a memo the
  // plans query and both payment-availability probes would run twice on the
  // very pages this is meant to speed up.
  assert.match(controller, /protected function kioskAvailablePlans\(Gym \$gym\)/);
  assert.match(controller, /\$this->kioskRequestMemo\['plans\.'\.\$gym->id\] \?\?=/);
  assert.match(controller, /return \$this->kioskRequestMemo\['payments\.'\.\$gym->id\] = \[/);
  assert.match(controller, /return \$this->kioskRequestMemo\['renewal\.'\.\$gym->id\] = \[/);
});
