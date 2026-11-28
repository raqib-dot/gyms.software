import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

test('every kiosk check-in attaches the photo the live feed shows', () => {
  assert.match(source, /const captureCheckInAuditPhoto = async \(payload: KioskPayload, checkInId: number\)/);
  assert.match(source, /`\/check-in\/\$\{checkInId\}\/webcam-capture`, \{ webcam_capture: image \}/);
  assert.match(source, /const checkInId = Number\(data\?\.check_in_id \?\? checkIn\?\.id \?\? 0\);/);

  const submitStart = source.indexOf('const submit = async (selectedMethod = method');
  assert.notEqual(submitStart, -1);
  const submitSource = source.slice(submitStart, source.indexOf('const openMethodOverlay =', submitStart));
  assert.match(submitSource, /if \(mode === 'check-in'\) \{[\s\S]{0,320}queueCheckInAuditPhoto\(payload, data\);/);

  // Failed attempts carry a check_in_id too, so the feed gets a face for those as well.
  const queueIndex = submitSource.indexOf('queueCheckInAuditPhoto(payload, data);');
  const failureIndex = submitSource.indexOf("if (data.success === false && data.requires_renewal");
  assert.ok(queueIndex < failureIndex, 'the capture is queued before the failure branches return');

  const guestStart = source.indexOf('const GuestRegistration = ');
  const guestSource = source.slice(guestStart, source.indexOf('const AppHeader', guestStart) + 1 || guestStart + 4000);
  assert.match(guestSource, /queueCheckInAuditPhoto\(payload, data\);/);
});

test('the capture never blocks or breaks the check-in', () => {
  assert.match(source, /void captureCheckInAuditPhoto\(payload, checkInId\)\.catch\(\(error\) => \{/);
  assert.match(source, /console\.error\('Check-in photo capture failed \(non-blocking\):', error\);/);
  assert.match(source, /allowFailurePayload: true/);
});

test('captures are upright, downscaled and not blank frames', () => {
  assert.match(source, /const CHECK_IN_CAPTURE_BOUNDS = \{ maxWidth: 640, maxHeight: 480 \};/);
  assert.match(source, /drawRotatedFrame\(video, canvas, cameraRotationFor\(payload\), CHECK_IN_CAPTURE_BOUNDS\);/);
  assert.match(source, /bounds\?: \{ maxWidth: number; maxHeight: number \},/);
  assert.match(source, /const frameLooksBlank = \(ctx: CanvasRenderingContext2D, width: number, height: number\): boolean/);
  assert.match(source, /for \(let attempt = 0; attempt < 3 && image === ''; attempt \+= 1\)/);
});

test('one shared camera serves the scanner, the photo steps and the capture', () => {
  assert.match(source, /const kioskCamera = \(\(\) => \{/);
  assert.match(source, /facingMode: \{ ideal: 'user' \}/);
  assert.match(source, /window\.addEventListener\('pagehide', stop\);/);
  assert.match(source, /const frameSource = async \(\): Promise<HTMLVideoElement>/);

  // No component opens its own stream or stops the shared one behind the others' backs.
  assert.doesNotMatch(source, /navigator\.mediaDevices\.getUserMedia\(\{ video: true, audio: false \}\)/);
  assert.doesNotMatch(source, /streamRef/);
  assert.equal(source.match(/navigator\.mediaDevices\.getUserMedia\(/g).length, 1);
});
