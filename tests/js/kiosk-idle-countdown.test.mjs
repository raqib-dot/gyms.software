import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');
const layout = readFileSync(new URL('../../resources/views/layouts/kiosk.blade.php', import.meta.url), 'utf8');

test('the page reload waits while React counts the member down', () => {
  // The layout fires a cancelable event before reloading — that is the hook we use.
  assert.match(layout, /dispatchIdleEvent\('kiosk:idle-timeout'[\s\S]{0,200}\}, true\);/);
  assert.match(layout, /if \(!shouldContinue\) \{\s*return;\s*\}/);

  assert.match(source, /const useOwnsIdleTimeout = \(active = true\): void =>/);
  assert.match(source, /document\.addEventListener\('kiosk:idle-timeout', holdOff\);/);
  assert.match(source, /document\.removeEventListener\('kiosk:idle-timeout', holdOff\);/);
});

test('every screen with an "Are you still there?" countdown holds the reload off', () => {
  // Registration and fingerprint enrolment own the screen outright, as does
  // the guard on the renewal and photo panels; the PIN, QR, RFID and visitor
  // overlays only while open; the register pages only while they have a home
  // URL to return to; the card reader only while a payment is waiting on the
  // member.
  assert.equal(source.match(/useOwnsIdleTimeout\(\);/g).length, 3);
  assert.equal(source.match(/useOwnsIdleTimeout\(open\);/g).length, 4);
  assert.equal(source.match(/useOwnsIdleTimeout\(active\);/g).length, 1);
  assert.equal(source.match(/useOwnsIdleTimeout\(waiting\);/g).length, 1);

  // One count-down hook per screen, all still wired to the warning.
  assert.equal(source.match(/= useIdleCountdown\(/g).length, 8);
  assert.match(source, /const KIOSK_IDLE_ACTIVE_MS {2}= 60_000;/);
  assert.match(source, /const KIOSK_IDLE_WARNING_MS = 30_000;/);
  assert.match(source, /const PIN_ENTRY_IDLE_REDIRECT_MS = KIOSK_IDLE_ACTIVE_MS \+ KIOSK_IDLE_WARNING_MS;/);
});

test('the register pages count down 30s, then warn for 15s before going home', () => {
  assert.match(source, /const REGISTER_IDLE_ACTIVE_MS = 30_000;/);
  assert.match(source, /const REGISTER_IDLE_WARNING_MS = 15_000;/);
  assert.match(source, /const REGISTER_IDLE_REDIRECT_MS = REGISTER_IDLE_ACTIVE_MS \+ REGISTER_IDLE_WARNING_MS;/);

  // The warning ring must be told its own length, or it renders a 15s
  // countdown against the 30s sign-in arc and barely moves. The shared hook,
  // member registration and fingerprint enrolment all pass it.
  assert.match(source, /warningSeconds = KIOSK_IDLE_WARNING_MS \/ 1000/);
  assert.equal(source.match(/warningSeconds=\{REGISTER_IDLE_WARNING_MS \/ 1000\}/g).length, 3);
  assert.match(source, /<CircularCountdown totalSeconds=\{warningSeconds\}/);

  // The landing, both site-visitor steps, and the guest form share the hook.
  assert.equal(source.match(/useRegisterIdleReturn\(payload[,)]/g).length, 4);

  // Member registration keeps its own wiring (it resets a multi-step form) but
  // runs on the same clock.
  assert.match(source, /const returnHomeWhenIdle = useLatestCallback\(\(\) => \{\n\s{8}resetRegistrationState\(\);\n\s{8}kioskGo\(registrationHomeUrl\);/);
  assert.match(source, /<RegistrationIdleGuard paused=\{idlePaused\} onTimeout=\{returnHomeWhenIdle\} \/>/);
  assert.equal(source.match(/REGISTRATION_IDLE_REDIRECT_MS/g), null);
});

test('the registration countdown does not re-render the form', () => {
  // The hook sets state ten times a second and again on every pointer move.
  // Called inside MemberRegistration, that re-rendered four steps of form, the
  // camera panel and every field each time. It now lives in a component of its
  // own that draws nothing until the warning is due.
  const guardStart = source.indexOf('const RegistrationIdleGuard = React.memo(');
  assert.notEqual(guardStart, -1, 'RegistrationIdleGuard is gone');
  const guard = source.slice(guardStart, source.indexOf('\n});', guardStart));
  assert.match(guard, /= useIdleCountdown\(\n\s{8}REGISTER_IDLE_REDIRECT_MS,\n\s{8}onTimeout,\n\s{8}paused,\n\s{8}REGISTER_IDLE_WARNING_MS,/);
  assert.match(guard, /REGISTRATION_IDLE_EVENTS\.forEach\(\(evt\) => window\.addEventListener\(evt, resetIdleTimer, \{ passive: true \}\)\);/);

  const formStart = source.indexOf('const MemberRegistration = ({ payload }');
  const form = source.slice(formStart, source.indexOf('\n};', formStart));
  assert.doesNotMatch(form, /useIdleCountdown\(/);
  // A member at the card reader is still not idle.
  assert.match(form, /const idlePaused = busy \|\| cardReader\.waiting \|\| cardPaid \|\| !!registrationResult\n\s{8}\|\| \(waitingForEmailTap && !emailTapWaitOver\);/);
  // And it must be worked out after cardPaid, or reading it throws at render.
  assert.ok(form.indexOf('const cardPaid = hasPaidPlan') < form.indexOf('const idlePaused ='), 'idlePaused must come after cardPaid');
});

test('the countdown waits while the member is on their phone tapping the email link', () => {
  // Step 4 tells them to open the email on their phone. That takes longer than
  // 45 seconds and none of it touches the kiosk, so the form used to be wiped
  // while they were doing what the screen asked.
  const formStart = source.indexOf('const MemberRegistration = ({ payload }');
  const form = source.slice(formStart, source.indexOf('\n};', formStart));

  assert.match(form, /const waitingForEmailTap = step === 4 && verificationOutstanding && !existingMember;/);
  assert.ok(form.indexOf('const verificationOutstanding =') < form.indexOf('const waitingForEmailTap ='), 'waitingForEmailTap must come after verificationOutstanding');
  assert.ok(form.indexOf('const waitingForEmailTap =') < form.indexOf('const idlePaused ='), 'idlePaused must come after waitingForEmailTap');

  // Not for ever: a kiosk someone walked away from still goes home.
  assert.match(source, /const EMAIL_LINK_IDLE_GRACE_MS = 180_000;/);
  assert.match(form, /window\.setTimeout\(\(\) => setEmailTapWaitOver\(true\), EMAIL_LINK_IDLE_GRACE_MS\);/);
  assert.match(form, /setEmailTapWaitOver\(false\);[\s\S]{0,400}\}, \[waitingForEmailTap\]\);/);
});

test('a renewal or photo panel the member walked away from does not wait for the next person', () => {
  // Both open over the sign-in screen. That screen is the kiosk's home, where
  // the layout's idle timer leaves the page as it is, so the panels need a
  // clock of their own or they stay up until somebody touches them.
  const guardStart = source.indexOf('const SignInPanelIdleGuard = React.memo(');
  assert.notEqual(guardStart, -1, 'SignInPanelIdleGuard is missing');
  const guard = source.slice(guardStart, source.indexOf('\n});', guardStart));
  assert.match(guard, /useOwnsIdleTimeout\(\);/);
  assert.match(guard, /= useIdleCountdown\(\n\s{8}PIN_ENTRY_IDLE_REDIRECT_MS,\n\s{8}onTimeout,\n\s{8}paused,\n\s{8}KIOSK_IDLE_WARNING_MS,/);
  assert.match(guard, /REGISTRATION_IDLE_EVENTS\.forEach\(\(evt\) => window\.addEventListener\(evt, resetTimer, \{ passive: true \}\)\);/);
  assert.match(guard, /<KioskIdleWarning remainingMs=\{remainingMs\} onDismiss=\{resetTimer\} fullPage \/>/);

  const photoStart = source.indexOf('const PhotoCapturePanel = ({');
  const photo = source.slice(photoStart, source.indexOf('\n};', photoStart));
  // Only an upload in flight holds the clock.
  assert.match(photo, /<SignInPanelIdleGuard paused=\{busy\} onTimeout=\{onIdleTimeout\} \/>/);
  // The photo panel covers the sign-in tiles, so it needs a way out that is
  // not "save a photo": the next person's face would go on this member's
  // profile. It also says whose photo it is.
  assert.match(photo, /<button\s+type="button"\s+onClick=\{onClose\}\s+disabled=\{busy\}\s+aria-label="Close"/);
  assert.match(photo, /Profile photo required\{memberName \? ` for \$\{memberName\}` : ''\}/);

  const renewalStart = source.indexOf('const RenewalPanel = ({');
  const renewal = source.slice(renewalStart, source.indexOf('\n};', renewalStart));
  // A member at the card reader is not idle, and a charged card that could
  // not be recorded keeps its "do not pay again" message.
  assert.match(renewal, /<SignInPanelIdleGuard paused=\{busy \|\| cardReader\.busy \|\| cardReader\.waiting \|\| settlementStuck\} onTimeout=\{onIdleTimeout\} \/>/);

  // The sign-in screen hands both panels the same way home, on the sign-in
  // terminal and on the check-out and classes screens.
  assert.match(source, /const abandonMemberPanels = \(\) => \{\n\s+setRenewal\(null\);\n\s+setPhotoContext\(null\);\n\s+setStatus\(null\);\n\s+redirectToKioskHome\(payload\);\n\s+\};/);
  assert.equal((source.match(/<RenewalPanel [^\n]*onIdleTimeout=\{/g) || []).length, 2);
  assert.equal((source.match(/<PhotoCapturePanel [^\n]*onClose=\{[^\n]*onIdleTimeout=\{/g) || []).length, 2);
});
