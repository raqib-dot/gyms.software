import assert from 'node:assert/strict';
import test from 'node:test';

import {
  initialAccessMethodOverlay,
  postSuccessAccessMethodOverlay,
  preferredInitialAccessMethod,
} from '../../resources/js/kiosk/accessMethodDefaults.js';

test('check-in kiosks start on the home screen instead of opening QR', () => {
  const methods = { pin: true, qr_code: true, fingerprint: true };

  assert.equal(preferredInitialAccessMethod('check-in', methods), 'pin');
  assert.equal(initialAccessMethodOverlay('check-in', methods), null);
});

test('non check-in modes do not auto-open the QR scanner', () => {
  const methods = { pin: true, qr_code: true, fingerprint: true };

  assert.equal(preferredInitialAccessMethod('classes', methods), 'pin');
  assert.equal(initialAccessMethodOverlay('classes', methods), null);
});

test('falls back to the first enabled method when QR is unavailable', () => {
  const methods = { pin: true, qr_code: false, fingerprint: true };

  assert.equal(preferredInitialAccessMethod('check-in', methods), 'pin');
  assert.equal(initialAccessMethodOverlay('check-in', methods), null);
});

test('returns to the kiosk home screen after a successful check-in', () => {
  const methods = { pin: true, qr_code: true, fingerprint: true };

  assert.equal(postSuccessAccessMethodOverlay('check-in', methods), null);
});
