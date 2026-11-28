import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');
const controller = read('app/Http/Controllers/KioskController.php');
const service = read('app/Services/CheckInService.php');
const api = read('routes/api.php');

test('the sign-in landing offers the RFID tile when the gym enables it', () => {
  // One metadata list drives every sign-in tile; RFID joined it rather than
  // being bolted on beside it.
  assert.match(kiosk, /rfid: \{\s*\n\s*label: 'RFID Card',\s*\n\s*subtitle: 'Tap your card',/);
  assert.match(kiosk, /const signInMethodOrder: StaticKioskMethodId\[\] = \['fingerprint', 'qr_code', 'pin', 'rfid'\];/);
  assert.match(kiosk, /const options = signInMethodOrder\.filter\(\(id\) => methods\[id\]\);/);

  // Class booking has no RFID endpoint, so its chip toolbar keeps the
  // original three methods.
  assert.match(kiosk, /const staticKioskMethodOrder: StaticKioskMethodId\[\] = \['fingerprint', 'qr_code', 'pin'\];/);
  assert.match(kiosk, /const ACCESS_METHOD_CHIPS = staticKioskMethodOrder\.map/);
});

test('the RFID tile drives the shared card overlay on both doors', () => {
  // The same overlay serves sign-in and sign-out; only the button's verb
  // changes, so the two doors cannot drift apart.
  assert.equal(kiosk.match(/<RfidEntryOverlay/g).length, 2);
  assert.match(kiosk, /actionLabel = 'Sign out',/);
  assert.match(kiosk, /actionLabel="Sign in"/);
});

test('an RFID tap signs a member in through the full membership checks', () => {
  // Check-in is not check-out: the card must run the same performCheckIn
  // path as PIN and QR — membership validation, capacity, desk hold, the
  // renewal offer — not just stamp a row.
  assert.match(api, /Route::post\('\/check-in\/rfid', \[KioskController::class, 'checkInByRfid'\]\);/);
  assert.match(controller, /public function checkInByRfid\(Request \$request, string \$token\): JsonResponse/);
  assert.match(service, /public function checkInByRfid\(int \$gymId, string \$cardId\): CheckIn/);
  assert.match(service, /return \$this->performCheckIn\(\$gymId, \$user, 'rfid'\);/);
  assert.match(service, /throw CheckInException::invalidRfidCard\(\);/);

  const checkIn = controller.slice(
    controller.indexOf('public function checkInByRfid'),
    controller.indexOf('public function checkOutByPin'),
  );
  // Gated like every other method: the setting AND the package feature.
  assert.match(checkIn, /kioskAllowsMethodForGym\(\$gym, 'rfid'\)/);
  assert.match(checkIn, /hasFeature\('kiosk_rfid'\)/);
  // A typed card number is as guessable as a PIN, so it shares the PIN
  // brute-force budget.
  assert.match(checkIn, /GymAccessRules::pinMaxAttempts\(\$gym\)/);
  assert.match(checkIn, /RateLimiter::tooManyAttempts\(\$rateLimitKey, \$maxAttempts\)/);
  // Failures carry what the kiosk needs: the audit photo anchor and the
  // renewal offer for a lapsed member the card DID identify.
  assert.match(checkIn, /'check_in_id' => \$failedCheckIn\?->id/);
  assert.match(checkIn, /buildRenewalPayloadForMember\(\$token, \$member, \$failureReason, \$gym\)/);
  assert.match(checkIn, /return \$this->successResponse\(\$checkIn\);/);
});

test('a card tap is throttled and named on both doors', () => {
  // Sign-out resolves the SAME sequential member_number, so leaving it
  // unthrottled made it a member-enumeration and who-is-in-the-building
  // oracle whose every hit also force-signed-out a present member.
  const checkOut = controller.slice(
    controller.indexOf('public function checkOutByRfid'),
    controller.indexOf('protected const VISITOR_SIGN_OUT_WINDOW_HOURS'),
  );
  assert.match(checkOut, /RateLimiter::tooManyAttempts\(\$rateLimitKey, \$maxAttempts\)/);
  assert.match(checkOut, /RateLimiter::hit\(\$rateLimitKey, \$lockoutSeconds\)/);

  // Cards that RESOLVE cost budget too, on both doors — metering only the
  // misses left a sweep of sequential member numbers free, which is the whole
  // attack. Their own looser budget, since the 5-strike PIN one would lock a
  // terminal after five honest taps.
  const signIn = controller.slice(
    controller.indexOf('public function checkInByRfid'),
    controller.indexOf('public function checkOutByPin'),
  );
  assert.match(checkOut, /\$this->cardTapBudgetSpent\(\$request, \$gymId\)/);
  assert.match(checkOut, /\$this->spendCardTap\(\$request, \$gymId\);/);
  assert.match(signIn, /\$this->cardTapBudgetSpent\(\$request, \$gymId\)/);
  assert.match(signIn, /\$this->spendCardTap\(\$request, \$gymId\);/);
  // Both budgets are per tablet AND per link: the tablet key comes from a
  // header the caller chooses.
  assert.match(controller, /\$linkKey = \$this->linkWideRateLimitKey\(\$request, 'rfid-tap', \$gymId\);\s*\n\s*if \(! RateLimiter::tooManyAttempts\(\$linkKey, self::CARD_TAP_LINK_MAX_REQUESTS\)\)/);
  assert.match(checkOut, /RateLimiter::hit\(\$linkRateLimitKey, \$lockoutSeconds\)/);
  assert.match(signIn, /RateLimiter::hit\(\$linkRateLimitKey, \$lockoutSeconds\)/);

  // The exception carries its reason: the message is British-spelled, so the
  // message-sniffing fallback would file a bad card as 'unknown_error'.
  const exception = read('app/Exceptions/CheckInException.php');
  assert.match(exception, /'failure_reason' => 'invalid_rfid_card'/);
  assert.match(controller, /\$reason === 'invalid_rfid_card' \|\| \(\$reason === 'rate_limited' && \$method === 'rfid'\) => 'Invalid Card Entry'/);

  // A card number is NOT a secret — it is printed on the member card and
  // sequential at most gyms, and the overlay offers a field to type it into.
  // Only PIN and fingerprint may move a physical barrier; QR is excluded on
  // the same grounds despite being signed.
  assert.match(controller, /in_array\(\$checkIn->check_in_method, \['pin', 'fingerprint'\], true\)/);
  assert.doesNotMatch(controller, /\['pin', 'fingerprint', 'rfid'\]/);
});

test('a card carrying the member QR payload works across a gym network', () => {
  // The camera accepts a partner gym's member QR payload; the wedge reader
  // beside it must not refuse the identical string. Member numbers are only
  // unique per gym, so that fallback stays scoped to the door gym.
  assert.match(service, /resolveLinkedGymIdsForGym\(\$homeGymId\)/);
  // The home-gym lookup has to step past the gym scope, which would pin it
  // to the door gym and never find a partner gym's member.
  assert.match(service, /->withoutGlobalScope\('gym'\)\s*\n\s*->where\('gym_id', \$homeGymId\)\s*\n\s*->where\('id', \(int\) \$decoded\['member_id'\]\)/);
  assert.match(service, /User::where\('gym_id', \$gymId\)\s*\n\s*->where\('member_number', \$cardId\)/);
});

test('a card verify cannot strand the terminal, and a wedge burst keeps it awake', () => {
  // The overlay pauses its idle countdown while busy and holds off the blade
  // backstop reload, so a request with no deadline parks the kiosk on
  // "Checking..." until staff clear it — the exact failure PIN was fixed for.
  assert.match(kiosk, /const RFID_VERIFY_TIMEOUT_MS = 12000;/);
  assert.match(kiosk, /isRfidSubmit\s*\n\s*\? RFID_VERIFY_TIMEOUT_MS/);
  assert.match(kiosk, /That took too long\. Please tap your card again\./);

  // A wedge burst lands on document.body, outside the portal's React tree, so
  // the window handler has to note the activity itself.
  assert.match(kiosk, /noteActivityRef\.current\(\);/);
});
