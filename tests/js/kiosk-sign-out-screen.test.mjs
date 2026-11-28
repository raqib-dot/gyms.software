import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');
const controller = read('app/Http/Controllers/KioskController.php');
const service = read('app/Services/CheckInService.php');
const api = read('routes/api.php');
const surface = read('resources/css/kiosk-surface.css');
const kit = read('resources/design-system/ui_kits/kiosk/kiosk.css');

test('the sign-out landing shows the mockup, one card per enabled method', () => {
  // The check-out terminal used to render the generic chip toolbar. It is the
  // mockup's five cards now, drawn from one metadata list so labels, icons and
  // order cannot drift apart.
  assert.match(kiosk, /const signOutMethodTiles = \[/);
  for (const copy of [
    "description: 'Enter your PIN to sign out.'",
    "description: 'Scan the QR code to sign out.'",
    "description: 'Sign out as a registered visitor.'",
    "description: 'Use your fingerprint to sign out.'",
    "description: 'Tap your RFID card to sign out.'",
  ]) {
    assert.ok(kiosk.includes(copy), `missing tile copy: ${copy}`);
  }
  assert.match(kiosk, /Choose a method to sign out from the facility\./);
  assert.match(kiosk, /Before you leave/);
  assert.match(kiosk, /Please ensure you have signed out\. Thank you!/);
  assert.match(kiosk, /Contact reception or staff for assistance\./);

  // Method cards obey the gym's settings. The Visitor card is not an access
  // method: it used to follow data.allowGuest, which merges the check-out
  // terminal's own settings snapshot over the gym's. That snapshot holds
  // allow_guest_checkin even though the check-out settings card never renders
  // the switch, so one save of that card hid the tile for good and every site
  // visitor who signed in at reception reached a sign-out screen with no way
  // off it. The tile follows the gym's Site visitors switch now, which the
  // owner sets on the Terminals page and no terminal snapshot can override.
  assert.match(kiosk, /tile\.id === 'visitor' \? siteVisitorsOn : Boolean\(methods\[tile\.id\]\)/);
  assert.match(kiosk, /const siteVisitorsOn = payload\.data\?\.allowSiteVisitors !== false;/);
  assert.doesNotMatch(kiosk, /const allowVisitor =/);
  const overrides = controller.slice(controller.indexOf('kioskScreenOverrides(string $screen'));
  const checkOut = overrides.slice(overrides.indexOf("if ($screen === 'check-out')"), overrides.indexOf("if ($screen === 'registration')"));
  assert.match(checkOut, /'allowSiteVisitors' => SiteVisitors::enabledFor\(\$gym\)/);
  assert.doesNotMatch(checkOut, /allowGuestCheckInForGym/);

  // The RFID method reaches the payload gated the same way the other three
  // are: the setting AND the package feature.
  assert.match(controller, /'rfid' => \$this->kioskAllowsMethodForGym\(\$gym, 'rfid'\) && \$gym->hasFeature\('kiosk_rfid'\)/);

  // The landing styles exist in both the surface partial and the kit source.
  for (const css of [surface, kit]) {
    assert.match(css, /\.kiosk-signout-grid \{[^}]*justify-content: center;/s);
    assert.match(css, /\.kiosk-signout-tile \{/);
    assert.match(css, /\.kiosk-signout-bar \{/);
  }
});

test('every sign-out method lands on the goodbye mockup', () => {
  const start = kiosk.indexOf('const CheckOutConfirmation = ({');
  assert.notEqual(start, -1);
  const screen = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // The mockup's copy, verbatim: the blue name inside the goodbye, the lede,
  // the receipt labels, both buttons and the three footer pieces.
  assert.match(screen, /Goodbye, <span className="kiosk-signout-done-name">\{name\}\.<\/span>/);
  assert.match(screen, /You are signed out\. Have a great rest of your day!/);
  assert.match(screen, />Signed out<\/span>/);
  assert.match(screen, /Leave feedback/);
  assert.match(screen, />Home<\/span>/);
  assert.match(screen, /Return to home screen/);
  assert.match(screen, /Staff Assistance/);
  assert.match(screen, /Get help from staff/);
  assert.match(screen, /Returning to the sign-out screen in \{Math\.max\(0, secondsLeft\)\}s/);

  // A visitor has no training session, so their second stat is the visit.
  assert.match(screen, /const isVisitor = result\.guest === true;/);
  assert.match(screen, /\{isVisitor \? 'Visit duration' : 'Session duration'\}/);

  // The receipt reads the same 12-hour clock the header shows.
  assert.match(screen, /formatKioskMeridiemTime\(checkedOutAt, locale\)/);
  assert.match(kiosk, /const formatKioskDuration = \(minutes: number\): string =>/);

  // The confirmation carries the sign-out landing's own chrome — header,
  // footer cards and the brand pill — not the generic content shell.
  assert.match(screen, /<KioskHelpOverlay open=\{helpOpen\}/);
  assert.match(screen, /<KioskPoweredBy \/>/);
  assert.doesNotMatch(screen, /<KioskShell/);

  // Its styles exist in both the surface partial and the kit source.
  for (const css of [surface, kit]) {
    assert.match(css, /\.kiosk-signout-done-badge \{/);
    assert.match(css, /\.kiosk-signout-done-card \{/);
    assert.match(css, /\.kiosk-signout-done-stat-label \{[^}]*text-transform: uppercase;/s);
    assert.match(css, /\.kiosk-signout-done-footer \{/);
  }

  // The guest endpoint is what marks the result as a visitor's.
  assert.match(controller, /'guest' => true,/);
});

test('an RFID tap reaches a real endpoint and signs the member out', () => {
  // The reader is a keyboard wedge: it types the card and presses Enter, with
  // nothing on screen focused. The overlay listens at the window for exactly
  // that, and keeps a visible field as the manual fallback.
  assert.match(kiosk, /const RfidEntryOverlay = \(\{/);
  assert.match(kiosk, /data-kiosk-rfid-overlay="true"/);
  assert.match(kiosk, /window\.addEventListener\('keydown', handleKeyDown\)/);
  assert.match(kiosk, /body\.card_id = cardId;/);

  // A failed read clears the buffer so the next tap does not append to it.
  assert.match(kiosk, /if \(selectedMethod === 'rfid'\) \{\s*\n\s*setCard\(''\);/);

  // The card resolves to what gyms actually program onto cards — the member
  // QR payload or the member number — in ONE place both doors share.
  assert.match(api, /Route::post\('\/check-out\/rfid', \[KioskController::class, 'checkOutByRfid'\]\);/);
  assert.match(controller, /public function checkOutByRfid\(Request \$request, string \$token\): JsonResponse/);
  assert.match(service, /public function findMemberByRfidCard\(int \$gymId, string \$cardId\): \?User/);
  assert.match(service, /MemberQrPayload::decode\(\$cardId\)/);
  assert.match(service, /->where\('member_number', \$cardId\)/);
  assert.equal(controller.match(/findMemberByRfidCard\(/g).length, 1);
  assert.match(controller, /'RFID check-out is not enabled for this gym\.'/);
});

test('a visitor signs out from the live sign-out sheet', () => {
  // The list is fetched when the overlay opens — who is still in the building
  // right now, not who was when the page loaded.
  assert.match(kiosk, /const VisitorSignOutOverlay = \(\{/);
  assert.match(kiosk, /requestJson\(payload, '\/check-out\/visitors', undefined, \{ method: 'GET' \}\)/);
  assert.match(kiosk, /requestJson\(payload, '\/check-out\/guest', \{ check_in_id: id \}\)/);
  assert.match(kiosk, /No visitors are signed in right now\./);

  // The sheet is the light mockup: eyebrow, heading and lede over a
  // two-column table, with each row's time shown the way the header clock
  // shows it (12-hour, upper-cased meridiem).
  assert.match(kiosk, /className="kiosk-visitor-overlay"/);
  assert.match(kiosk, /Tap your name to sign out/);
  assert.match(kiosk, /Select your name from the list below to complete sign out\./);
  assert.match(kiosk, /<span>Visitor name<\/span>/);
  assert.match(kiosk, /<span>Signed in<\/span>/);
  // The sheet spans seven days, so a row from before today has to say which
  // day it was: a bare clock time cannot tell last night from Tuesday.
  assert.match(kiosk, /formatKioskVisitStart\(visitor\.checked_in_at, locale\)/);
  assert.match(kiosk, /const formatKioskVisitStart = /);
  assert.match(kiosk, /Yesterday, \$\{time\}/);
  for (const css of [surface, kit]) {
    assert.match(css, /\.kiosk-visitor-card \{/);
    assert.match(css, /\.kiosk-visitor-table-head \{/);
    assert.match(css, /\.kiosk-visitor-row \{/);
    assert.match(css, /\.kiosk-visitor-scroll-hint \{/);
  }

  // A touch screen shows no scrollbar, so a lobby fuller than the card gets a
  // floating arrow that pages the list and disappears at the bottom.
  assert.match(kiosk, /className="kiosk-visitor-scroll-hint"/);
  assert.match(kiosk, /onScroll=\{updateScrollHint\}/);
  assert.match(kiosk, /aria-label="Scroll for more visitors"/);
  assert.match(kiosk, /data-kiosk-visitor-row="true"/);

  // Failures read as kiosk copy: an answer the API composed (throttled, visit
  // already closed) is shown verbatim, while a raw network error — which only
  // rethrows the browser's own message — falls back to the see-staff lines.
  assert.match(kiosk, /const visitorErrorMessage = \(/);
  assert.match(kiosk, /typeof \(error as \{ status\?: number \}\)\.status === 'number'/);
  assert.match(kiosk, /visitorErrorMessage\(error, 'Could not load the visitor list\. Please see staff\.'\)/);
  assert.match(kiosk, /visitorErrorMessage\(error, 'Unable to sign the visitor out\. Please see staff\.'\)/);
  assert.match(kiosk, /Loading visitors\.\.\./);
  assert.match(kiosk, /The visitor list did not load\./);

  // A 200 carrying something that is not our JSON — a captive portal, a
  // filtering proxy — must reach that "did not load" state rather than an
  // empty roster. Telling somebody standing at the terminal that they are not
  // signed in is a claim about a person, and it must never come from a failure.
  assert.match(kiosk, /unreadableBody = response\.status !== 204;/);
  assert.match(kiosk, /if \(unreadableBody\) \{\n\s*throw apiError\(/);

  // The 12-hour face itself, not just its call site.
  assert.match(kiosk, /const formatKioskMeridiemTime = /);
  assert.match(kiosk, /hour12: true,\s*\n\s*\}\)\.format\(safeDate\)\.toUpperCase\(\)/);

  // A visitor sign-out lands on the same receipt a member's does.
  assert.match(kiosk, /onVisitorSignedOut=\{\(result\) => \{/);
  assert.match(kiosk, /setCheckOutResult\(result\);/);

  // Server side: only open guest visits are listed and closable, and the list
  // carries what the paper sheet would — name, company, reason, time in.
  assert.match(api, /Route::get\('\/check-out\/visitors', \[KioskController::class, 'checkOutVisitors'\]\);/);
  assert.match(api, /Route::post\('\/check-out\/guest', \[KioskController::class, 'guestCheckOut'\]\);/);
  assert.match(controller, /public function checkOutVisitors\(Request \$request, string \$token\): JsonResponse/);
  assert.match(controller, /public function guestCheckOut\(Request \$request, string \$token\): JsonResponse/);

  // Both endpoints read one helper, so the sheet can never offer a row the
  // sign-out call would then refuse. It spans the linked gyms exactly as
  // member sign-out does — a visitor signed in at the sister site was
  // otherwise the only person on site who could not leave from this desk.
  const openVisits = controller.slice(
    controller.indexOf('protected function openGuestVisitsForTerminal'),
    controller.indexOf('public function checkOutVisitors'),
  );
  assert.match(openVisits, /->guests\(\)/);
  assert.match(openVisits, /->currentlyInGym\(\)/);
  assert.match(openVisits, /whereIn\('gym_id', \$this->resolveLinkedGymIdsForGym\(\$gym\)\)/);
  assert.equal(controller.match(/openGuestVisitsForTerminal\(\$gym\)/g).length, 2);

  const visitors = controller.slice(controller.indexOf('public function checkOutVisitors'), controller.indexOf('public function guestCheckOut'));
  // The column list is built with array_filter now, one entry per line, because
  // guest_category is absent on a tenant database that has not migrated yet.
  for (const column of ['id', 'guest_name', 'guest_company', 'guest_category', 'checked_in_at']) {
    assert.match(visitors, new RegExp(`'${column}'`));
  }

  // The sheet says what each visitor signed in as, so whoever is leaving finds
  // their own row and the room can tell an ambulance crew from a parcel. It is
  // the tile they tapped, resolved to a label server-side — never the reason.
  assert.match(visitors, /VisitorCategory::label\(\$visit->guest_category\)/);
  assert.match(kiosk, /<span>Visitor type<\/span>/);
  assert.match(kiosk, /className="kiosk-visitor-type"/);
  assert.match(kiosk, /String\(visitor\.category \|\| ''\)\.trim\(\) \|\| 'Guest'/);
  // Four columns now, in both stylesheets, or the header and the rows drift.
  for (const css of [surface, kit]) {
    assert.match(css, /grid-template-columns: minmax\(0, 1fr\) 12rem 11rem 2\.25rem;/);
    assert.match(css, /\.kiosk-visitor-type \{/);
  }
  // The registration kiosk is what puts the category on the record.
  assert.match(kiosk, /visitor_category: category\.key,/);

  // A rolling window, not "today": a visitor who arrived before midnight must
  // still find their row to tap after it, and this list is their only way to
  // sign themselves out.
  assert.doesNotMatch(visitors, /->today\(\)/);
  assert.match(visitors, /subHours\(self::VISITOR_SIGN_OUT_WINDOW_HOURS\)/);

  // The reason somebody gave for their visit ("interview with X") is not
  // something the terminal reads back out to whoever taps Visitor.
  assert.doesNotMatch(visitors, /guest_reason_for_visit/);
  assert.doesNotMatch(kiosk, /visitor\.reason/);

  // The sheet names everyone on site and its ids close their visits, so both
  // endpoints are throttled against a sweep.
  assert.match(controller, /protected function throttleVisitorSignOut\(/);
  assert.equal(controller.match(/throttleVisitorSignOut\(\$request/g).length, 2);
});

test('fingerprint sign-out behaves exactly like fingerprint sign-in', () => {
  // The sign-out landing drives the same shared submit — capture, unclear
  // retries, sounds — as the sign-in screen, and check-out now answers a
  // near-miss with the same retryable payload check-in sends, so the kiosk
  // re-prompts instead of turning the member away.
  const checkOutFp = controller.slice(
    controller.indexOf('public function checkOutByFingerprint'),
    controller.indexOf('protected function checkOutResolvedMember'),
  );
  assert.match(checkOutFp, /lastIdentificationResult\(\)/);
  assert.match(checkOutFp, /'fingerprint_retryable' => true/);
  assert.match(checkOutFp, /'failure_reason' => 'fingerprint_unclear'/);
  assert.match(checkOutFp, /'failure_reason' => 'fingerprint_not_recognized'/);

  // The full-screen "not recognised" answer shows at both doors.
  assert.match(kiosk, /const FingerprintUnrecognizedNotice = \(\{ mode \}/);
  assert.equal(kiosk.match(/<FingerprintUnrecognizedNotice mode=\{mode\} \/>/g).length, 2);
  assert.match(kiosk, /Please try again, or see staff to sign out\./);
});

test('the sign-out terminal switches screens in place like sign-in does', () => {
  // Its two reachable screens — home and feedback — are SPA routes now, warmed
  // at boot, so the receipt's feedback button and every return home paint from
  // memory instead of paying a page load.
  assert.match(kiosk, /'\/checkout': 'check-out',/);
  assert.match(kiosk, /'\/feedback': 'feedback',/);
  assert.match(kiosk, /payload\.screen === 'check-out' \|\| payload\.screen === 'feedback'/);
  assert.match(kiosk, /routes\.home \|\| routes\.checkOut,/);

  // The endpoint only serves a screen to the link type whose page controller
  // would serve it — and feedback keeps its setting gate.
  assert.match(controller, /'check-out', 'feedback' => \[KioskLink::TYPE_CHECK_OUT\]/);
  assert.match(controller, /\$screen === 'feedback' && ! \$this->showFeedbackPromptForGym\(\$gym\)/);
});
