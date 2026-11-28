// Runs after `npm install`. Reports whether the DigitalPersona addon is built.
// It never fails the install: the relay gateway does not need the addon, and the
// fingerprint component starts without it (reporting the scanner as not ready).
const path = require('path');

const addonPath = path.join(__dirname, '..', 'build', 'Release', 'dpudd-addon.node');

try {
  require(addonPath);
  console.log(`[kiosk-service] dpudd-addon loaded from ${addonPath}`);
} catch {
  console.log('[kiosk-service] dpudd-addon is not built. Fingerprint capture needs it.');
  console.log('[kiosk-service] On a PC with the DigitalPersona SDK run: npm run build:addon (see docs/BUILD_ADDON.md)');
}
