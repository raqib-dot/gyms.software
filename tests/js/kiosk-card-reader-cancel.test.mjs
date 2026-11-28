import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');
const till = read('resources/js/pos-register/services/stripeTerminal.js');

const hookStart = kiosk.indexOf('const useCardReaderPayment = (payload: KioskPayload) => {');
const hookSource = kiosk.slice(hookStart, kiosk.indexOf('const CardReaderPrompt = ({', hookStart));

const promptStart = kiosk.indexOf('const CardReaderPrompt = ({');
const promptSource = kiosk.slice(promptStart, kiosk.indexOf('\n};', promptStart));

test('a cancel on the reader takes the kiosk off the tap-your-card prompt', () => {
  assert.notEqual(hookStart, -1);
  assert.notEqual(promptStart, -1);

  // Cancelling on the reader leaves the server's payment open — it still
  // wants a payment method — so the plain poll never settles it. Saying so
  // only in the error line left the member looking at "Tap your card" with
  // nothing asking for a card.
  assert.match(hookSource, /phase === 'canceled' \|\| phase === 'failed'/);
  assert.match(hookSource, /setPayment\(\(current\) => \(current && !current\.settled\s*\? \{ \.\.\.current, readerStopped: message \}/);
  assert.match(promptSource, /const checking = !payment\.settled && payment\.readerStopped !== '' && !busy;/);
  assert.match(promptSource, /\{checking \? \([\s\S]*Checking your payment[\s\S]*\) : failed \? \(/);
});

test('the reader saying a payment failed is checked with the server before Try again is offered', () => {
  // The SDK reports every confirm that went wrong as "failed", including one
  // where the tablet lost its network after Stripe charged the card. Settling
  // on its word showed "Payment not taken" with Try again, and the member
  // paid twice.
  assert.doesNotMatch(hookSource, /settled: true, succeeded: false/);

  // The poll asks for a cancel instead, straight away and until it is
  // answered. The server asks Stripe first and keeps a payment that went
  // through.
  assert.match(hookSource, /readerStopped\s*\? await requestJson\(payload, `\/card-reader\/payments\/\$\{encodeURIComponent\(reference\)\}\/cancel`, \{\}\)/);
  assert.match(hookSource, /if \(readerStopped\) \{\s*void tick\(\);/);
  assert.match(hookSource, /\}, \[payload, payment\?\.reference, payment\?\.settled, payment\?\.readerStopped\]\);/);

  // The reader's reason is shown only once the server says nobody was charged.
  assert.match(hookSource, /next\.settled && !next\.succeeded\s*\? \{ \.\.\.next, readerStopped: current\.readerStopped, failureMessage: current\.readerStopped \}/);

  // No way to start another payment while the answer is outstanding.
  const checking = promptSource.slice(promptSource.indexOf('{checking ? ('), promptSource.indexOf(') : failed ? ('));
  assert.doesNotMatch(checking, /<button/);
});

test('a renewal the server hands back as already paid is not put on the reader again', () => {
  assert.match(hookSource, /started\.collectionMode === 'native_sdk' && !started\.settled/);
});

test('the kiosk stops polling once a payment has settled', () => {
  // The prompt only turns into "Payment not taken" for a settled payment, so
  // settling is also what ends the poll.
  assert.match(hookSource, /if \(!payment \|\| payment\.settled\) \{/);
});

test('the till already settles a reader cancel, and still does', () => {
  // The till was the surface that got this right; the kiosk was the outlier.
  // If this ever stops being true the kiosk fix above is worth revisiting.
  assert.match(till, /phase === 'canceled' \|\| phase === 'failed'/);
  assert.match(till, /settleNativeOutcome\(phase, detail\.message \|\| ''\)/);
});
