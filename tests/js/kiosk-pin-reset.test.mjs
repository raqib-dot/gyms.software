import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

test('a failed PIN attempt clears the entered digits for a fresh retry', () => {
  const submitStart = source.indexOf('const submit = async');
  const catchStart = source.indexOf('} catch (error) {', submitStart);
  const catchSource = source.slice(catchStart, source.indexOf('} finally {', catchStart));

  assert.notEqual(submitStart, -1);
  assert.notEqual(catchStart, -1);
  assert.match(catchSource, /const errorPayload = payloadFromError\(error\);/);
  assert.match(catchSource, /if \(selectedMethod === 'pin'\) \{\s*setPin\(''\);\s*\}/);

  // The pad follows the screen down to an empty PIN and takes presses again.
  const overlayStart = source.indexOf('const PinEntryOverlay = ({');
  const overlaySource = source.slice(overlayStart, source.indexOf('const QrEntryOverlay', overlayStart));
  assert.match(overlaySource, /if \(value === enteredRef\.current\) \{\s*return;\s*\}/);
  assert.match(overlaySource, /setEntered\(value\);/);
  assert.match(overlaySource, /if \(value\.length < PIN_LENGTH\) \{\s*submittedRef\.current = '';/);
  assert.match(overlaySource, /if \(!busy\) \{\s*inFlightRef\.current = false;/);
});

test('opening a sign-in method drops whatever the last one had in flight', () => {
  const start = source.indexOf('const openMethodOverlay = (');
  const openSource = source.slice(start, source.indexOf('const closeMethodOverlay = (', start));

  assert.notEqual(start, -1);
  assert.match(openSource, /submitAbortRef\.current\?\.abort\(\);/);
  assert.match(openSource, /submitInFlightRef\.current = false;/);
  assert.match(openSource, /setBusy\(false\);/);
});

test('PIN entry uses the shared sixty-second active period and thirty-second warning before returning home', () => {
  assert.match(source, /const KIOSK_IDLE_ACTIVE_MS\s*=\s*60_000;/);
  assert.match(source, /const KIOSK_IDLE_WARNING_MS\s*=\s*30_000;/);
  assert.match(source, /const PIN_ENTRY_IDLE_REDIRECT_MS = KIOSK_IDLE_ACTIVE_MS \+ KIOSK_IDLE_WARNING_MS;/);

  const overlayStart = source.indexOf('const PinEntryOverlay = ({');
  const overlaySource = source.slice(overlayStart, source.indexOf('const QrEntryOverlay', overlayStart));
  assert.notEqual(overlayStart, -1);
  assert.match(overlaySource, /useIdleCountdown\(\s*PIN_ENTRY_IDLE_REDIRECT_MS,/);
  assert.match(overlaySource, /KIOSK_IDLE_WARNING_MS/);
  assert.match(overlaySource, /onPointerDown=\{noteActivity\}/);
  assert.match(overlaySource, /onKeyDown=\{noteActivity\}/);

  const usageStart = source.indexOf("activeMethodOverlay === 'pin'");
  const usageSource = source.slice(usageStart, source.indexOf("activeMethodOverlay === 'qr_code'", usageStart));
  assert.match(usageSource, /closeMethodOverlay\(\);/);
  assert.match(usageSource, /redirectToKioskHome\(payload\);/);
});

test('React PIN keypad uses instant touch-safe input handling', () => {
  const keypadStart = source.indexOf('const PinKeypad = React.memo(({');
  const keypadSource = source.slice(keypadStart, source.indexOf('PinKeypad.displayName', keypadStart));

  assert.notEqual(keypadStart, -1);
  assert.match(source, /type PinPadChange = React\.Dispatch<React\.SetStateAction<string>>;/);
  assert.match(keypadSource, /onPointerDown=\{\(event\) => handleKeyPress\(event, digit\)\}/);
  assert.doesNotMatch(keypadSource, /onClick=\{\(\) => \{/);
  assert.doesNotMatch(keypadSource, /disabled=\{disabled\}/);
  assert.match(keypadSource, /event\.preventDefault\(\);/);
  assert.match(keypadSource, /onPress\('clear'\)/);
  assert.match(keypadSource, /onPress\('delete'\)/);
  assert.match(keypadSource, /onPress\('digit', digit\)/);
  assert.match(source, /previousPin\.length < PIN_LENGTH \? `\$\{previousPin\}\$\{digit\}` : previousPin/);

  const overlayStart = source.indexOf('const PinEntryOverlay = ({');
  const overlaySource = source.slice(overlayStart, source.indexOf('const QrEntryOverlay', overlayStart));
  assert.match(overlaySource, /window\.addEventListener\('keydown', handleKeyDown\);/);
  assert.match(overlaySource, /\^\s*\\d\$/);
  assert.match(overlaySource, /event\.key === 'Backspace'/);
  assert.match(overlaySource, /event\.key === 'Escape'/);
  assert.match(overlaySource, /event\.key === 'Enter'/);
  assert.match(overlaySource, /applyKey\('delete'\);/);
  assert.match(overlaySource, /applyKey\('clear'\);/);
  assert.match(overlaySource, /submitEntered\(\);/);
});
