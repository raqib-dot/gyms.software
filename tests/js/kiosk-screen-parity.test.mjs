import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');
const surface = read('resources/css/kiosk-surface.css');
const kit = read('resources/design-system/ui_kits/kiosk/kiosk.css');

test('every kiosk screen renders inside the sign-in shell', () => {
  // Sign-in and member registration set the terminal's look. The other six used
  // to render on a dark admin-style panel, so a member crossing from sign-in to
  // classes or POS walked into what looked like a different product.
  // CheckOutConfirmation is not here: like the sign-out landing, its mockup
  // carries its own chrome (kiosk-sign-out-screen.test.mjs pins it).
  for (const screen of [
    'const AccessScreen',
    'const RegistrationLanding',
    'const GuestCheckInDisabledScreen',
    'const MemberGuestRegistration',
    'const VisitorCategoryScreen',
    'const VisitorDetailScreen',
    'const PosScreen',
    'const FeedbackScreen',
  ]) {
    const start = kiosk.indexOf(screen);
    assert.notEqual(start, -1, `${screen} is gone`);
    const body = kiosk.slice(start, kiosk.indexOf('\n};', start));
    assert.match(body, /<KioskShell/, `${screen} does not render inside KioskShell`);
  }

  // The dark components those screens used are gone with them.
  for (const dead of ['const ScreenShell =', 'const MethodButtons =', 'const RegistrationTile =', 'const VisitorFieldShell =']) {
    assert.doesNotMatch(kiosk, new RegExp(dead.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')), `${dead} should have been removed`);
  }
});

test('the shell carries the chrome sign-in established', () => {
  const start = kiosk.indexOf('const KioskShell = ({');
  assert.notEqual(start, -1);
  const shell = kiosk.slice(start, kiosk.indexOf('\n};', start));

  assert.match(shell, /className="kiosk-header-brand"/);
  assert.match(shell, /className="kiosk-time"/);
  assert.match(shell, /className="kiosk-body"/);
  assert.match(shell, /className="kiosk-footer"/);
  // Home goes through kioskGo so it switches in place where the terminal can.
  assert.match(shell, /kioskGo\(homeUrl\)/);

  for (const css of [surface, kit]) {
    // Content screens start at the top; sign-in centres its single row of tiles.
    assert.match(css, /\.kiosk-shell--content \.kiosk-body \{[^}]*justify-content: flex-start;/s);
  }
});

test('the class picker shows what the old dropdown threw away', () => {
  // The payload has carried capacity, booked_count and trainer all along; the
  // <select> rendered only a name and a start time, so a member could pick a
  // class that was already full and only find out on submit.
  assert.match(kiosk, /const classSpotsRemaining = \(schedule: AnyRecord\): number \| null =>/);
  // capacity 0 means uncapped, not "nobody may book".
  assert.match(kiosk, /if \(!Number\.isFinite\(capacity\) \|\| capacity <= 0\) \{\s*\n\s*return null;/);
  assert.match(kiosk, /spots === 1 \? 'spot' : 'spots'/);
  assert.match(kiosk, /disabled=\{full && !waitlist\}/);
  assert.match(kiosk, /Trainer: \{String\(schedule\.trainer\)\}/);
});

test('a full class with a waitlist is still bookable, and the foyer count moves', () => {
  // The booking endpoint puts a member on the waitlist itself when the class is
  // full, so disabling the card on `full` alone turned a joinable class into a
  // dead end.
  assert.match(kiosk, /const waitlist = Boolean\(schedule\.has_waitlist_space\);/);
  assert.match(kiosk, /disabled=\{full && !waitlist\}/);
  assert.match(kiosk, /waitlist \? 'Full — join the waitlist' : 'Full'/);
  assert.match(kiosk, /\{String\(schedule\.location\)\}/);

  // "N checked in" was written once at page load and then frozen, on a terminal
  // that sits on the same page all day.
  assert.match(kiosk, /const OCCUPANCY_REFRESH_MS = 60_000;/);
  assert.match(kiosk, /requestJson\(payload, '\/occupancy'/);
  // Only the sign-in screen shows it.
  assert.match(kiosk, /if \(mode !== 'check-in'\) \{\s*\n\s*return;\s*\n\s*\}\s*\n\s*\n\s*let cancelled = false;/);
});

test('QR works on every screen that offers it, and records how it arrived', () => {
  // Sign-in has always offered the camera. Check-out and class booking rendered
  // only a text field, so on a camera-only terminal the QR chip was a dead end.
  // Three overlays now: sign-in, the sign-out landing, and class booking.
  assert.equal(kiosk.match(/<QrEntryOverlay/g).length, 3);
  assert.match(kiosk, /Scan with camera/);

  // That overlay used to be force-closed on anything but check-in, which shut
  // the camera the instant it opened.
  assert.match(kiosk, /if \(method === activeMethodOverlay\) \{\s*\n\s*return;/);
  assert.doesNotMatch(kiosk, /mode === 'check-in' && method === activeMethodOverlay/);

  // normalizeQrEntryMode persists this into failed-attempt audit context, where
  // it was permanently 'manual' — a mis-scan and a mistyped code looked the same.
  assert.match(kiosk, /body\.qr_entry_mode = overrides\.qrEntryMode \?\? 'manual';/);
  assert.equal(kiosk.match(/qrEntryMode: 'scanner'/g).length, 3);
});

test('check-out confirms the visit and is the way in to feedback', () => {
  const start = kiosk.indexOf('const CheckOutConfirmation = ({');
  assert.notEqual(start, -1);
  const screen = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // The classic terminal showed who left, at what time and how long they
  // trained. React only set a one-line status message.
  assert.match(screen, /duration_minutes/);
  assert.match(screen, /kiosk-signout-done-stat-value/);

  // Nothing else navigates to the feedback screen, so without this button the
  // feedback terminal is unreachable — and the gym's setting is what decides.
  assert.match(screen, /payload\.settings\?\.show_feedback_prompt === false/);
  assert.match(screen, /kioskGo\(feedbackUrl\)/);
});

test('the POS sells everything the payload offers, not just products', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  assert.notEqual(start, -1);
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // membershipPlans has always been in the payload and was never read.
  assert.match(pos, /payload\.data\?\.membershipPlans/);
  assert.match(pos, /item_type: 'membership'/);

  // Categories were rendered as inert pills.
  assert.match(pos, /setCategoryId\(String\(category\.id\)\)/);
  assert.match(pos, /String\(product\.product_category_id \?\? ''\) !== categoryId/);

  // A basket with no way to fix a mis-tap is a staff problem, not a member one.
  assert.match(pos, /const setQuantity = \(key: string, delta: number\)/);
  assert.match(pos, /const removeLine = \(key: string\)/);

  // payment_method was hardcoded to cash.
  assert.match(pos, /paymentMethod === 'cash' \? tenderedAmount : total/);
  assert.match(pos, /setPaymentMethod\('card'\)/);
  // Cash must cover the sale; card is authorised by the reader.
  assert.match(pos, /paymentMethod === 'card' \|\| change >= 0/);

  // Two of the six POS endpoints were wired; these are the rest that matter.
  assert.match(pos, /\/pos\/barcode\?barcode=/);
  assert.match(pos, /\/pos\/customer\//);
});

test('the help panel is real again, and reachable from every screen', () => {
  // The sign-in screen called window.showHelp, which the deleted Blade layout
  // defined. With that layout gone the language chip and the Staff Assistance
  // button were doing nothing at all.
  assert.doesNotMatch(kiosk, /window as any\)\.showHelp/);
  assert.match(kiosk, /const KioskHelpOverlay = \(\{ open, onClose \}/);
  assert.match(kiosk, /aria-label="Need help\?"/);

  // Escape and the backdrop both close it: a member who opens it by accident
  // must always have a way back.
  assert.match(kiosk, /if \(event\.key === 'Escape'\) \{\s*\n\s*onClose\(\);/);
  assert.match(kiosk, /if \(event\.target === event\.currentTarget\) onClose\(\);/);

  // Sign-in, the sign-out landing and the sign-out confirmation keep their own
  // chrome, so they and the shared shell each open it.
  assert.equal(kiosk.match(/<KioskHelpOverlay open=\{helpOpen\}/g).length, 4);
  const shellStart = kiosk.indexOf('const KioskShell = ({');
  const shell = kiosk.slice(shellStart, kiosk.indexOf('\n};', shellStart));
  assert.match(shell, /Staff Assistance/);
});

test('feedback can be attributed to the member who just signed out', () => {
  // The API accepts member_id and validates it against the gym, but nothing
  // ever sent one — so an "anonymous" toggle promised attribution it could not
  // deliver. Feedback is a separate page load, so check-out hands the member on.
  assert.match(kiosk, /rememberCheckOutMember\(\s*\n\s*String\(payload\.token \|\| ''\),/);
  assert.match(kiosk, /member_id: anonymous \? null : \(signedOutMember\?\.id \?\? null\)/);

  // sessionStorage, not the URL: a member id is personal data and has no
  // business in a query string or a server log.
  assert.match(kiosk, /kiosk:check-out:member:\$\{token\}/);
  assert.doesNotMatch(kiosk, /member=\$\{.*member.*id/i);

  // Consumed once, and only offered when there is somebody to attribute to.
  assert.match(kiosk, /forgetCheckOutMember\(String\(payload\.token \|\| ''\)\);/);
  assert.match(kiosk, /\{signedOutMember \? \(/);
});

test('the POS can collect money owed at reception', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // Kiosk sign-in renewal and member registration both write a
  // kiosk_pending_recall transaction when the member picks "pay at reception",
  // and KioskPayAtReceptionRecallFlowTest shows that member is then BLOCKED from
  // signing in until it is settled. Only the POS can settle it, so without this
  // the money is never taken and the member is locked out.
  assert.match(pos, /\/pos\/pending-recalls\?limit=100/);
  assert.match(pos, /recall_transaction_id: Number\(recall\.id\)/);

  // The server re-prices from the stored transaction, so a recall must NOT send
  // items or a discount from the local cart.
  const ternary = pos.indexOf('const body: AnyRecord = recall');
  const recallBranch = pos.slice(pos.indexOf('? {', ternary), pos.indexOf('}\n                : {', ternary));
  assert.notEqual(recallBranch, '');
  assert.doesNotMatch(recallBranch, /items:/);
  assert.doesNotMatch(recallBranch, /discount_amount:/);
  assert.match(pos, /const discountEntered = recall \? 0 :/);

  // Selecting a recall replaces the basket rather than joining it.
  assert.match(pos, /setRecall\(row\);\s*\n\s*setCart\(\[\]\);/);
  // And the list refreshes once it is settled.
  assert.match(pos, /setRecall\(null\);\s*\n\s*setRenewMembershipId\(0\);\s*\n\s*void loadRecalls\(\);/);
});

test('a membership can never be sold without a member attached', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // KioskController::posStoreTransaction raises "customer_id is required when
  // selling a membership" AFTER createTransaction and processTransactionPayment
  // have committed — Payment row written, payment_status=paid, stock decremented
  // — and there is no outer transaction to roll back. The obvious retry (attach
  // the member, press Pay again) therefore takes the money a SECOND time.
  assert.match(pos, /const sellsMembership = cart\.some\(\(line\) => line\.item_type === 'membership'\)/);
  assert.match(pos, /!sellsMembership \|\| customer !== null/);
  assert.match(pos, /disabled=\{customer === null\}/);
  assert.match(pos, /Attach the member before selling a membership\./);

  // The server also sells at most one plan per transaction, and raises that in
  // the same place — after the money is taken. Swap, never stack, and never
  // above quantity 1.
  assert.match(pos, /current\.filter\(\(item\) => item\.item_type !== 'membership'\)/);
  assert.match(pos, /line\.item_type === 'membership' \? 1 : next/);
});

test('a card paid at Stripe is not billed again at reception', () => {
  // KioskController builds the Stripe success URL with payment_status /
  // payment_provider / payment_token, and register/member requires the last two
  // whenever pay_at_reception is false. Nothing read the return, so submit
  // always sent pay_at_reception:true — the card was charged and the member was
  // ALSO filed as owing at the desk.
  assert.match(kiosk, /params\.get\('payment_status'\)/);
  assert.match(kiosk, /body\.payment_provider = payment\.provider;/);
  assert.match(kiosk, /body\.payment_token = payment\.token;/);
  assert.match(kiosk, /pay_at_reception: hasPaidPlan && !cardPaid && payAtReceptionEnabled/);

  // The token only settles the plan it was taken for.
  assert.match(kiosk, /payment\.planId === '' \|\| payment\.planId === String\(form\.membership_plan_id\)/);

  // Survives the round trip, and the params are stripped so a reload cannot
  // replay a payment.
  assert.match(kiosk, /const REGISTRATION_DRAFT_VERSION = 2;/);
  assert.match(kiosk, /clean\.searchParams\.delete\(key\)/);

  // The outcome is shown outside the step sub-branches, which is where the
  // shared status banner lives — a member must never be left guessing.
  assert.match(kiosk, /setPaymentNotice\(\{ tone: 'error', message: 'Payment cancelled\./);
  assert.match(kiosk, /role="status"/);
});

test('the check-in renewal button reaches Stripe and comes back', () => {
  // createCheckInRenewalPaymentSession requires a provider and 422s without one,
  // so this button did nothing at all.
  assert.match(kiosk, /const provider = renewalPaymentOptions\.card_present_enabled/);
  assert.match(kiosk, /requestJson\(payload, '\/check-in\/renewal\/payment-session', \{\s*\n\s*provider,/);

  // And there is no webhook fallback, so the return leg has to be handled here
  // or a completed checkout leaves the money taken and the membership expired.
  assert.match(kiosk, /const useCheckInRenewalReturn = \(/);
  assert.match(kiosk, /'\/check-in\/renewal\/complete'/);
  assert.match(kiosk, /Please see a staff member — your payment went through\./);
});

test('the POS renews the membership staff asked it to', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // MembershipController bounces staff here with ?renew_membership_id=. Without
  // it the sale skips posStoreTransaction's renewal branch and falls through to
  // createMembership: the member is charged, a DUPLICATE membership is written,
  // and the expired one is never extended.
  assert.match(pos, /get\('renew_membership_id'\)/);
  assert.match(pos, /\/pos\/renewal-context\//);
  assert.match(pos, /renew_membership_id: renewMembershipId > 0 \? renewMembershipId : null/);
});

test('the POS shows prices in the gym currency', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // Every price on this screen was formatted as pounds whatever the gym
  // traded in, while the sale was recorded in the gym's own currency.
  assert.match(pos, /const currency = String\(payload\.gym\?\.currency \|\| 'GBP'\)/);
  assert.doesNotMatch(pos, /, 'GBP'\)/);
  const controller = read('app/Http/Controllers/KioskController.php');
  assert.match(controller, /'currency' => strtoupper\(trim\(\(string\) \(\$gym->currency \?: 'GBP'\)\)\),/);
});

test('a POS sale ends with a receipt and the change due', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // completeSale discarded the whole response and cleared the basket at once,
  // so the change figure vanished at the exact moment the till opened and the
  // customer could not be given a receipt at all. The route, controller and
  // view were all live and simply unreachable.
  assert.match(pos, /setLastSale\(\{/);
  assert.match(pos, /Change due \{formatCurrency\(lastSale\.change, currency\)\}/);
  assert.match(pos, /pos\/transactions\/\$\{Number\(lastSale\.transaction\.id\)\}\/receipt/);

  // Only the outcome flags the server actually sends.
  for (const flag of ['membership_created', 'membership_renewed', 'membership_activated']) {
    assert.match(pos, new RegExp(flag));
  }
});

test('the member is asked for the waiver instead of it being asserted for them', () => {
  // Every kiosk form hardcoded waiver_accepted:true and marketing_consent:false,
  // so the gym's "Require waiver" control did nothing and nobody was ever asked.
  assert.doesNotMatch(kiosk, /waiver_accepted: true/);
  assert.equal(kiosk.match(/waiver_accepted: !waiverRequired \|\| waiverAccepted/g).length, 4);
  assert.equal(kiosk.match(/marketing_consent: marketingConsent/g).length, 3);
  // The visitor form collects no email, so there is nobody to email — but the
  // value it sends is the truth rather than an assertion.
  assert.match(kiosk, /const waiverRequired = payload\.data\?\.requireWaiver !== false;/);

  // Read the payload flag, not payload.settings: getKioskSettings applies no
  // defaults, so the settings key is absent on a gym that never saved kiosk
  // settings while requireWaiverForGym() still returns true.
  assert.match(kiosk, /const waiverRequired = payload\.data\?\.requireWaiver !== false;/);

  // And an unaccepted waiver blocks the submit rather than being sent as true.
  assert.match(kiosk, /waiverRequired && !waiverAccepted/);
});

test('the gym logo is visible on the light shell', () => {
  // logo-white.png is 100% white pixels and the shell is a white gradient, so
  // the brand mark rendered as a blank 44px gap on every screen.
  assert.doesNotMatch(kiosk, /logo-white\.png/);
  // The payload has carried the gym's own logo all along.
  assert.match(kiosk, /payload\.gym\?\.logoUrl \|\| '\/images\/logo-black\.png'/);
  assert.match(kiosk, /event\.currentTarget\.src = '\/images\/logo-black\.png'/);
});

test('every kiosk layout carries the powered-by brand mark', () => {
  // One shared pill, black wordmark, rendered by all five page layouts:
  // KioskShell, the sign-in landing, the sign-out landing, the sign-out
  // confirmation, and registration.
  assert.match(kiosk, /const KioskPoweredBy = \(\) => \(/);
  assert.match(kiosk, /kiosk-powered-by__logo/);
  assert.equal(kiosk.match(/<KioskPoweredBy \/>/g).length, 5);
});

test('the POS can discount a sale', () => {
  const start = kiosk.indexOf('const PosScreen = ({');
  const pos = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // The API has always validated discount_amount/discount_type; the React POS
  // sent neither, so staff could not discount at the desk.
  assert.match(pos, /discount_type: discountValue > 0 \? discountType : null/);

  // For a percentage the server reads discount_amount as the percent. The
  // screen sent the money it had worked out instead, so 10% off 50.00 went up
  // as 5, the server took 5% and charged 47.50 against 45.00 on screen.
  assert.match(pos, /const discountSent = discountType === 'percentage' \? Math\.min\(100, discountEntered\) : discountValue;/);
  assert.match(pos, /discount_amount: discountValue > 0 \? discountSent : null/);

  // Percentage is capped at 100 and fixed cannot exceed the basket, so a
  // mis-typed discount can never drive the total negative.
  assert.match(pos, /Math\.min\(100, discountEntered\)/);
  assert.match(pos, /Math\.min\(subtotal, discountEntered\)/);
  assert.match(pos, /Math\.max\(0, subtotal - discountValue\)/);

  // Money is rounded at every step so float drift never reaches the change due.
  assert.match(kiosk, /const roundMoney = \(value: number\): number =>/);
});

test('a half-finished registration survives a reload', () => {
  // A deploy landing or the idle reload used to cost the member everything they
  // had typed, including an address entered on an on-screen keyboard.
  assert.match(kiosk, /const REGISTRATION_DRAFT_VERSION = \d+;/);
  assert.match(kiosk, /kiosk:member-register:draft:\$\{token\}/);
  // sessionStorage, so the draft dies with the tab and the next member never
  // inherits it.
  assert.match(kiosk, /window\.sessionStorage\.setItem\(\s*\n?\s*registrationDraftKey\(token\)/);
  assert.match(kiosk, /clearRegistrationDraft\(String\(payload\.token \|\| ''\)\);/);

  // The GoCardless handoff is minted once per plan; re-minting it against the
  // same registration leaves a stale session behind.
  assert.match(kiosk, /setHandoff\(draft\.handoff\);/);

  // Biometrics and photos must not outlive the page that captured them.
  const start = kiosk.indexOf('writeRegistrationDraft(String(payload.token');
  const write = kiosk.slice(start, start + 260);
  assert.doesNotMatch(write, /photoData|fingerprints/);
});

test('a visitor who leaves the registration form takes their details with them', () => {
  // A kiosk tab never closes, so the draft outlived the visitor: Home and the
  // sign-in links left it behind, and the next person to open Register got
  // the last one's name, email, phone and address.
  const start = kiosk.indexOf('const MemberRegistration = ({');
  assert.notEqual(start, -1);
  const screen = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // Not once a card has been charged: the draft is the only thing holding
  // the payment, and Home stays tappable when the automatic submit fails.
  // Clearing it left the card charged and nobody registered.
  //
  // Unless the server answered the paid submit with "already registered": the
  // first attempt went through and only the reply was lost. That draft can
  // never be finished, and kept, it came back for every later visitor with
  // Home and "Go to sign in" both unable to clear it.
  assert.match(screen, /const abandonDraft = useCallback\(\(\) => \{\s*(?:\/\/[^\n]*\s*)*if \(payment && !paidDraftAlreadyRegistered\.current\) \{\s*return;\s*\}\s*draftAbandoned\.current = true;\s*clearRegistrationDraft\(String\(payload\.token \|\| ''\)\);\s*\}, \[payload\.token, payment\]\);/);
  // Set by the submit that was refused, and only when it carried a payment.
  assert.match(screen, /if \(details\) \{\s*(?:\/\/[^\n]*\s*)*paidDraftAlreadyRegistered\.current = cardPaid;\s*showExistingMember\(details, error instanceof Error \? error\.message : 'This member already has an account\.'\);/);
  // A different email is a different account.
  assert.match(screen, /if \(key === 'email'\) \{[^}]*paidDraftAlreadyRegistered\.current = false;/);
  // Nothing writes it back while the next screen loads.
  assert.match(screen, /if \(!draftRestored\.current \|\| draftAbandoned\.current \|\| registrationResult\) \{\s*return;/);

  // Home in the header, on the form and on the duplicate-fingerprint notice.
  assert.equal((screen.match(/<RegistrationHeader [^>]*onHome=\{abandonDraft\}/g) || []).length, 2);
  assert.match(kiosk, /<a href=\{homeUrl\} className="kreg-chip" onClick=\{onHome\}>/);
  // "Go to sign in", from the existing-member notice and the duplicate one.
  assert.match(screen, /<ExistingMemberNotice [^>]*onLeave=\{abandonDraft\}/);
  assert.match(kiosk, /<a className="kreg-btn is-primary" href=\{signInUrl\} onClick=\{onLeave\}>/);
  assert.match(screen, /<a href=\{homeUrl\} className="kreg-btn is-primary" onClick=\{abandonDraft\}>/);
  // The two returns nobody taps: the duplicate notice timing out, and an
  // empty fingerprint reader.
  assert.match(screen, /window\.setTimeout\(\(\) => \{ abandonDraft\(\); kioskGo\(homeUrl\); \}, 3500\)/);
  assert.match(screen, /if \(redirectToKioskHome\(payload\)\) \{\s*abandonDraft\(\);/);

  // The backstop for exits the form never hears about: a draft is stamped,
  // and one left untouched for a couple of minutes is dropped, not restored.
  assert.match(kiosk, /const REGISTRATION_DRAFT_MAX_AGE_MS = 2 \* 60_000;/);
  assert.match(kiosk, /JSON\.stringify\(\{ version: REGISTRATION_DRAFT_VERSION, savedAt: Date\.now\(\), \.\.\.draft \}\)/);
  const readStart = kiosk.indexOf('const readRegistrationDraft = (');
  const reader = kiosk.slice(readStart, kiosk.indexOf('\n};', readStart));
  assert.match(reader, /!\(age <= REGISTRATION_DRAFT_MAX_AGE_MS\)/);
  assert.match(reader, /window\.sessionStorage\.removeItem\(registrationDraftKey\(token\)\);\s*return null;/);
  // Stripe's page may hold someone longer than that, and a draft carrying a
  // taken payment is the only record of it.
  assert.match(reader, /!returningFromPayment && !draft\.payment &&/);
  assert.match(screen, /readRegistrationDraft\(String\(payload\.token \|\| ''\), paymentStatus !== ''\)/);
});

test('the result of a renewal is shown on the sign-in screen', () => {
  // The screen's status is only drawn inside the PIN, QR, fingerprint and card
  // overlays, and none is open when a renewal ends. A member back from Stripe
  // was shown nothing, not even "your payment went through, see staff".
  const start = kiosk.indexOf('const AccessScreen = ({');
  assert.notEqual(start, -1);
  const access = kiosk.slice(start, kiosk.indexOf('\n};', start));

  // Both ways a renewal ends put their message where the landing draws it.
  assert.match(access, /const onRenewalReturn = useCallback\(\(next: \{ tone: string; message: string \}\) => \{\s*setRenewalResult\(next\);/);
  assert.match(access, /onRenewalDone=\{\(message\) => \{ setRenewal\(null\); if \(message\) setRenewalResult\(\{ tone: 'success', message \}\); \}\}/);
  assert.match(access, /\{renewalResult \? \(\s*<RenewalResultNotice result=\{renewalResult\} onClose=\{\(\) => setRenewalResult\(null\)\} \/>/);

  const noticeStart = kiosk.indexOf('const RenewalResultNotice = ({');
  assert.notEqual(noticeStart, -1);
  const notice = kiosk.slice(noticeStart, kiosk.indexOf('\n};', noticeStart));
  assert.match(notice, /<OverlayPortal>/);
  assert.match(notice, /\{result\.message\}/);
  // It clears itself for the next member, and a problem stays up longer.
  assert.match(notice, /window\.setTimeout\(close, problem \? RENEWAL_RESULT_PROBLEM_MS : RENEWAL_RESULT_MS\)/);
  assert.match(notice, /onClick=\{close\}>OK<\/button>/);
});
