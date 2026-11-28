import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const bridgeSource = readFileSync(
  new URL('../../android-kiosk-webview/app/src/main/java/com/gymsoftware/kioskwebview/DigitalPersonaBridge.java', import.meta.url),
  'utf8',
);
const mainSource = readFileSync(
  new URL('../../android-kiosk-webview/app/src/main/java/com/gymsoftware/kioskwebview/MainActivity.java', import.meta.url),
  'utf8',
);

test('Android DigitalPersona bridge supports async cancellable capture', () => {
  assert.match(bridgeSource, /public void captureAsync\(String callbackId\)/);
  assert.match(bridgeSource, /public void cancelCapture\(String callbackId\)/);
  assert.match(bridgeSource, /ExecutorService/);
  assert.match(bridgeSource, /evaluateJavascript/);
  assert.match(bridgeSource, /activeReader\.CancelCapture\(\)/);
  assert.match(bridgeSource, /dispatchReaderReady\(callbackId\)/);
  assert.match(bridgeSource, /CaptureOutcome\.ready\(\)/);
  assert.match(bridgeSource, /reader_ready/);
  assert.match(mainSource, /new DigitalPersonaBridge\(getApplicationContext\(\), webView\)/);
});
