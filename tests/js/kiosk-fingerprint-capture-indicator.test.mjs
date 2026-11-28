import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

test('fingerprint sign in shows when a capture has been taken', () => {
  assert.match(source, /type FingerprintCapturePhase = 'idle' \| 'initializing' \| 'ready' \| 'captured' \| 'checking' \| 'unreadable';/);
  assert.match(source, /captureFingerprint\(payload,\s*\(\)\s*=>\s*{/);
  assert.match(source, /setFingerprintCapturePhase\('captured'\)/);
  assert.match(source, /capturePhase=\{fingerprintCapturePhase\}/);
  assert.match(source, /data-kiosk-fingerprint-captured="true"/);
  assert.match(source, /Fingerprint captured/);
  assert.match(source, /You can release your finger now\./);
  assert.match(source, /Release your finger\. Checking member\.\.\./);
});

test('fingerprint sign in auto-starts, please wait, and registered finger prompts', () => {
  assert.match(source, /const FINGERPRINT_READER_INITIALIZE_DELAY_MS = 1200;/);
  assert.match(source, /autoStartedRef/);
  assert.match(source, /setFingerprintCapturePhase\('initializing'\);/);
  const bodyForMethodStart = source.indexOf('const bodyForMethod = async');
  const bodyForMethodSource = source.slice(bodyForMethodStart, source.indexOf('const submit = async', bodyForMethodStart));
  const captureIndex = bodyForMethodSource.indexOf('const fingerprintCapture = captureFingerprint(payload,');
  const delayIndex = bodyForMethodSource.indexOf('const fingerprintReadyDelay = wait(FINGERPRINT_READER_INITIALIZE_DELAY_MS, signal)');
  assert.notEqual(captureIndex, -1);
  assert.notEqual(delayIndex, -1);
  assert.ok(captureIndex < delayIndex, 'fingerprint capture starts before the UI ready delay');
  assert.match(bodyForMethodSource, /await Promise\.race\(\[fingerprintReadyDelay, fingerprintCapture\.then\(\(\) => undefined\)\]\);/);
  assert.match(bodyForMethodSource, /body\.fingerprint_data = await fingerprintCapture;/);
  assert.match(source, /Please Wait/);
  assert.doesNotMatch(source, /Start scan/);
  assert.doesNotMatch(source, /Start Scan/);
  assert.match(source, /Place your registered finger on the scanner/);
});

test('fingerprint capture uses scanner_ready events before falling back to the timed prompt', () => {
  assert.match(source, /onReady\?: \(\) => void/);
  assert.match(source, /message\.type === 'scanner_ready'/);
  assert.match(source, /message\.type === 'reader_ready'/);

  const bodyForMethodStart = source.indexOf('const bodyForMethod = async');
  const bodyForMethodSource = source.slice(bodyForMethodStart, source.indexOf('const submit = async', bodyForMethodStart));

  assert.match(bodyForMethodSource, /let fingerprintReadyNotified = false;/);
  assert.match(bodyForMethodSource, /notifyFingerprintReady/);
  assert.match(bodyForMethodSource, /captureFingerprint\(payload,[\s\S]+signal,[\s\S]+notifyFingerprintReady/);
  assert.match(bodyForMethodSource, /wait\(FINGERPRINT_READER_INITIALIZE_DELAY_MS, signal\)\.then\(\(\) => \{/);
});

test('fingerprint sign in can be closed while the reader is active', () => {
  const closeButtonStart = source.indexOf('aria-label="Close fingerprint scanner"');
  assert.notEqual(closeButtonStart, -1);
  const closeButtonSource = source.slice(closeButtonStart - 220, closeButtonStart + 520);

  assert.doesNotMatch(closeButtonSource, /disabled=\{isActive\}/);
  assert.match(source, /const submitAbortRef = useRef<AbortController \| null>\(null\);/);
  assert.match(source, /captureFingerprint\(payload,[\s\S]+signal\)/);
  assert.match(source, /submitAbortRef\.current\?\.abort\(\);/);
  assert.match(source, /activeMethodOverlay === 'fingerprint'/);
});

test('access method overlays can be closed while a request is busy', () => {
  for (const label of ['Close PIN keypad', 'Close QR code entry', 'Close fingerprint scanner']) {
    const closeButtonStart = source.indexOf(`aria-label="${label}"`);
    assert.notEqual(closeButtonStart, -1, `${label} close button should exist`);
    const closeButtonSource = source.slice(closeButtonStart - 240, closeButtonStart + 560);

    assert.doesNotMatch(closeButtonSource, /disabled=\{busy\}/, `${label} should not be disabled by busy`);
    assert.doesNotMatch(closeButtonSource, /disabled=\{isActive\}/, `${label} should not be disabled by active capture`);
  }

  const closeMethodStart = source.indexOf('const closeMethodOverlay = () => {');
  const closeMethodSource = source.slice(closeMethodStart, source.indexOf('const clearSuccessResult', closeMethodStart));
  assert.notEqual(closeMethodStart, -1);
  assert.doesNotMatch(closeMethodSource, /if \(busy && !isClosingFingerprint\)/);
  assert.match(closeMethodSource, /submitAbortRef\.current\?\.abort\(\);/);
  assert.match(closeMethodSource, /submitInFlightRef\.current = false;/);
  assert.match(closeMethodSource, /setBusy\(false\);/);
});

test('fingerprint server verification uses a short abortable timeout', () => {
  assert.match(source, /const FINGERPRINT_VERIFY_TIMEOUT_MS = 10000;/);
  assert.match(source, /function createTimeoutSignal/);
  assert.match(source, /timeoutMs\?: number/);
  assert.match(source, /requestJson\(payload, endpoint\(selectedMethod\), body, \{\s*allowFailurePayload: true,\s*signal: abortController\.signal,\s*timeoutMs: isFingerprintSubmit\s*\n\s*\? FINGERPRINT_VERIFY_TIMEOUT_MS/);
});

test('fingerprint sign in retries unclear matches before hard failure', () => {
  assert.match(source, /const FINGERPRINT_UNCLEAR_RETRY_MIN_SCORE = 0\.25;/);
  assert.match(source, /const FINGERPRINT_UNCLEAR_MAX_RETRIES = 2;/);
  assert.match(source, /const isRetryableFingerprintUnclear = \(data: AnyRecord \| null\): boolean/);
  assert.match(source, /data\.fingerprint_retryable === true/);
  assert.match(source, /matchScore >= FINGERPRINT_UNCLEAR_RETRY_MIN_SCORE/);
  assert.match(source, /fingerprintRetryCount < FINGERPRINT_UNCLEAR_MAX_RETRIES/);
  assert.match(source, /Finger not clear, please place it flat again/);
});

test('an empty reader goes home quietly, a finger it turned away does not', () => {
  assert.match(source, /const isFingerprintNoImageCaptureFailure = \(error: unknown\): boolean =>/);
  assert.match(source, /capture failed\s*\(no image\)/i);
  assert.match(source, /const redirectToKioskHome = \(payload: KioskPayload\): boolean =>/);

  // The Android app sends one message whether nobody came near the reader or
  // the reader turned a finger away, so how long it waited tells them apart.
  assert.match(source, /const FINGERPRINT_NOBODY_THERE_MS = \d+;/);
  assert.match(source, /const fingerprintCaptureOutcome = \(error: unknown\): 'nobody_there' \| 'unreadable' \| 'other'/);
  assert.match(source, /waitedMs >= FINGERPRINT_NOBODY_THERE_MS \? 'nobody_there' : 'unreadable'/);
  assert.match(source, /const fingerprintCaptureError = /);
  assert.match(source, /Date\.now\(\) - waitingSince/);

  const submitStart = source.indexOf('const submit = async');
  // The submit body now has an inner catch of its own for the retry, so the
  // outer one is anchored on the abort check that only it contains.
  const submitCatchStart = source.indexOf('if (isAbortError(error)) {', submitStart);
  const submitCatchSource = source.slice(submitCatchStart, source.indexOf('} finally {', submitCatchStart));
  const quietIndex = submitCatchSource.indexOf("fingerprintCaptureOutcome(error) === 'nobody_there'");
  const beepIndex = submitCatchSource.indexOf('KioskSounds?.playError');

  assert.notEqual(quietIndex, -1);
  assert.notEqual(beepIndex, -1);
  assert.ok(quietIndex < beepIndex, 'the empty-reader return must happen before the error beep');
  assert.match(submitCatchSource, /setActiveMethodOverlay\(null\);/);
  assert.match(submitCatchSource, /redirectToKioskHome\(payload\);/);
  // A bare no-image check here is what used to send a member home in silence.
  assert.doesNotMatch(submitCatchSource, /isFingerprintNoImageCaptureFailure\(error\)/);
});

test('a finger the reader turned away is told so, and the scan starts again', () => {
  const submitStart = source.indexOf('const submit = async');
  const submitSource = source.slice(submitStart, source.indexOf('const openMethodOverlay', submitStart));

  assert.match(submitSource, /fingerprintCaptureOutcome\(error\) !== 'unreadable'/);
  assert.match(submitSource, /fingerprintUnreadableCount >= FINGERPRINT_UNREADABLE_MAX_RETRIES/);
  assert.match(submitSource, /setFingerprintCapturePhase\('unreadable'\)/);
  assert.match(submitSource, /await wait\(FINGERPRINT_UNREADABLE_RETRY_DELAY_MS, abortController\.signal\)/);

  // The member is standing at the reader, so this path never navigates.
  const retryStart = submitSource.indexOf("fingerprintCaptureOutcome(error) !== 'unreadable'");
  const retrySource = submitSource.slice(retryStart, submitSource.indexOf('continue;', retryStart));
  assert.doesNotMatch(retrySource, /redirectToKioskHome/);

  assert.match(source, /type FingerprintCapturePhase = [^;]*\| 'unreadable';/);
  assert.match(source, /data-kiosk-fingerprint-unreadable="true"/);
  assert.match(source, /Finger not read/);
  assert.match(source, /Lift your finger off the scanner\./);
  assert.match(source, /const FINGERPRINT_GAVE_UP_MESSAGE = /);
});

test('a half-filled registration survives a finger the reader turned away', () => {
  const registrationScanStart = source.indexOf('const scanFingerprint = async () => {');
  const registrationCatchStart = source.indexOf('} catch (error) {', registrationScanStart);
  const registrationCatchSource = source.slice(registrationCatchStart, source.indexOf('} finally {', registrationCatchStart));

  assert.match(registrationCatchSource, /captureOutcome === 'nobody_there'/);
  // Going home takes the draft with it, so the next visitor starts clean.
  assert.match(registrationCatchSource, /if \(redirectToKioskHome\(payload\)\) \{\s*abandonDraft\(\);/);

  const unreadableStart = registrationCatchSource.indexOf("captureOutcome === 'unreadable'");
  assert.notEqual(unreadableStart, -1);
  const unreadableSource = registrationCatchSource.slice(unreadableStart);
  assert.doesNotMatch(unreadableSource, /redirectToKioskHome/);
  assert.match(unreadableSource, /FINGERPRINT_UNREADABLE_MESSAGE/);
});

test('a fingerprint error nobody answers clears itself off the screen', () => {
  assert.match(source, /const FINGERPRINT_ERROR_DISMISS_MS = \d+;/);
  assert.match(source, /activeMethodOverlay === 'fingerprint' && !busy && status\?\.tone === 'error'/);
  assert.match(source, /window\.setTimeout\(closeMethodOverlay, FINGERPRINT_ERROR_DISMISS_MS\)/);
});

test('sign in success overlay follows the premium mockup layout', () => {
  assert.match(source, /data-kiosk-success-screen="true"/);
  assert.match(source, /data-kiosk-success-mockup-panel="true"/);
  assert.match(source, /successConfettiPieces/);
  assert.match(source, /Sign in\s*<span className="bg-gradient-to-r from-lime-300 to-cyan-300 bg-clip-text text-transparent">successful!<\/span>/);
  assert.match(source, /Welcome back,/);
  assert.match(source, /You have been signed in successfully\./);
  assert.match(source, /Enjoy your workout!/);
  assert.match(source, /data-kiosk-success-stat="member-id"/);
  assert.match(source, /data-kiosk-success-stat="check-in-time"/);
  assert.match(source, /data-kiosk-success-stat="access"/);
  assert.match(source, /data-kiosk-success-stat="membership-plan"/);
});
