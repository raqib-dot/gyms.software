import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as nodeModule from 'node:module';
import test from 'node:test';
import vm from 'node:vm';

const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

const start = kiosk.indexOf('const KioskFingerprintEnrolment = ({');
const enrolment = kiosk.slice(start, kiosk.indexOf('\n};', start));

// Older Node 22 releases lack stripTypeScriptTypes; the reader check only uses
// these few annotations, so dropping them by hand is enough there.
const stripTypeScriptTypes = nodeModule.stripTypeScriptTypes
  ?? ((code) => code
    .replace('(payload: KioskPayload, signal: AbortSignal): Promise<void>', '(payload, signal)')
    .replace(/ as any/g, '')
    .replace(/: WebSocket \| null/g, '')
    .replace(/next: \(\) => void/g, 'next')
    .replace(/: AnyRecord/g, ''));

/** checkFingerprintReader, run against a fake socket and a fake Android app. */
const readerCheck = ({ bridge = undefined } = {}) => {
  const from = kiosk.indexOf('const checkFingerprintReader = ');
  const to = kiosk.indexOf('\n};', from);
  assert.ok(from !== -1 && to > from, 'checkFingerprintReader moved');

  const source = stripTypeScriptTypes(kiosk.slice(from, to + 3))
    + '\nglobalThis.api = { checkFingerprintReader };';

  const sockets = [];
  const captures = [];
  const waits = [];
  class FakeSocket {
    constructor(url) {
      this.url = url;
      this.sent = [];
      this.closed = false;
      sockets.push(this);
    }

    send(data) {
      this.sent.push(JSON.parse(data));
    }

    close() {
      this.closed = true;
    }

    answer(message) {
      this.onmessage({ data: JSON.stringify(message) });
    }
  }

  const context = vm.createContext({
    window: { DigitalPersona: bridge },
    WebSocket: FakeSocket,
    FINGERPRINT_READER_CHECK_SETTLE_MS: 300,
    createAbortError: () => Object.assign(new Error('Aborted'), { name: 'AbortError' }),
    wait: (ms) => {
      waits.push(ms);
      return Promise.resolve();
    },
    captureFingerprint: (payload, onCaptured, signal, onReady) => new Promise((resolve, reject) => {
      captures.push({ signal, onReady, resolve, reject });
    }),
  });
  vm.runInContext(source, context);

  return { check: context.api.checkFingerprintReader, sockets, captures, waits };
};

const payload = { fingerprintWsUrl: 'ws://127.0.0.1:8765' };

test('no fingerprint is read for enrolment until the member taps for it', () => {
  // The prompt comes up after a PIN sign-in has already opened the gate. The
  // reader used to listen from the moment it appeared, so a member who walked
  // through left it armed and the next person's finger was saved on their
  // account.
  assert.notEqual(start, -1);
  assert.match(enrolment, /const \[confirmed, setConfirmed\] = useState\(false\);/);

  // Before the tap the effect only finds out whether a reader is there, and
  // returns before any of the three scans is set up.
  const gate = enrolment.indexOf('if (!confirmed) {');
  const gateEnd = enrolment.indexOf('return () => controller.abort();', gate);
  const scans = enrolment.indexOf('const captureScan = async');
  assert.ok(gate !== -1 && gateEnd !== -1 && scans !== -1);
  assert.ok(gate < gateEnd && gateEnd < scans, 'the scans must sit behind the confirmation');

  const probe = enrolment.slice(gate, gateEnd);
  // The check is stopped as soon as the reader has answered, and keeps nothing.
  assert.match(probe, /checkFingerprintReader\(payload, probe\.signal\)\.then\(resolve, reject\)/);
  assert.match(probe, /stopProbe\(\);\s*if \(!signal\.aborted\) \{\s*setVisible\(true\);/);
  assert.doesNotMatch(probe, /captureFingerprint|fingerprint-enrolment|setCapturedCount|requestJson/);
  // A terminal with no reader still never shows the question.
  assert.match(probe, /finish\('unavailable'\);/);

  // The tap starts the scans.
  assert.match(enrolment, /\}, \[enrolmentToken, payload, confirmed\]\);/);
  assert.match(enrolment, /onClick=\{\(\) => setConfirmed\(true\)\}>\s*<Fingerprint \/>\s*Add my fingerprint/);
  // Nothing invites a finger onto the reader before it.
  const question = enrolment.slice(enrolment.indexOf('{confirmed ? (\n                            <div className="kreg-scans">'));
  assert.match(question, /\) : \(\s*<button type="button" className="kreg-btn is-primary is-wide"/);
});

test('a Windows kiosk is asked for the reader status, never for a capture', async () => {
  // The fingerprint service carries on with a capture after its socket closes
  // and takes captures one at a time. A capture started only to see whether a
  // reader is there swallowed the first touch after "Add my fingerprint".
  const { check, sockets, captures } = readerCheck();
  const controller = new AbortController();

  const answer = check(payload, controller.signal);
  assert.equal(sockets.length, 1);
  assert.equal(sockets[0].url, 'ws://127.0.0.1:8765');

  sockets[0].onopen();
  assert.deepEqual(sockets[0].sent, [{ type: 'check_scanner' }]);

  // The greeting says nothing about a reader that has not been looked for yet.
  sockets[0].answer({ type: 'connected', scannerReady: false });
  sockets[0].answer({ type: 'scanner_status', ready: true, scannerReady: true });
  await answer;

  assert.equal(sockets[0].closed, true);
  assert.deepEqual(sockets[0].sent, [{ type: 'check_scanner' }]);
  assert.equal(captures.length, 0);
});

test('a Windows kiosk with no reader, or no service, is not asked the question', async () => {
  const noReader = readerCheck();
  const first = noReader.check(payload, new AbortController().signal);
  noReader.sockets[0].onopen();
  noReader.sockets[0].answer({ type: 'scanner_status', ready: false, scannerReady: false, reason: 'No URU 4500 devices detected.' });
  await assert.rejects(first, /No URU 4500 devices detected/);
  assert.equal(noReader.sockets[0].closed, true);

  const noService = readerCheck();
  const second = noService.check(payload, new AbortController().signal);
  noService.sockets[0].onerror();
  await assert.rejects(second, /Cannot connect to fingerprint service/);

  const notSetUp = readerCheck();
  await assert.rejects(notSetUp.check({ fingerprintWsUrl: '' }, new AbortController().signal), /not configured/);
  assert.equal(notSetUp.sockets.length, 0);
});

test('stopping the check on a Windows kiosk closes the socket', async () => {
  const { check, sockets } = readerCheck();
  const controller = new AbortController();

  const answer = check(payload, controller.signal);
  sockets[0].onopen();
  controller.abort();

  await assert.rejects(answer, (error) => error.name === 'AbortError');
  assert.equal(sockets[0].closed, true);
});

test('the Android app is asked by a capture, which is given time to start before it is stopped', async () => {
  // The app says the reader is ready just before it starts waiting for a
  // finger. A cancel that gets in first stops nothing.
  const { check, sockets, captures, waits } = readerCheck({ bridge: { captureAsync() {}, cancelCapture() {} } });
  const controller = new AbortController();

  const answer = check(payload, controller.signal);
  assert.equal(sockets.length, 0);
  assert.equal(captures.length, 1);
  assert.equal(captures[0].signal, controller.signal);

  captures[0].onReady();
  await answer;
  assert.deepEqual(waits, [300]);

  // No reader: the capture fails before the reader ever answers.
  const none = readerCheck({ bridge: { captureAsync() {}, cancelCapture() {} } });
  const failed = none.check(payload, new AbortController().signal);
  none.captures[0].reject(new Error('No fingerprint reader detected.'));
  await assert.rejects(failed, /No fingerprint reader detected/);
});

test('a reader still letting go of the check does not fail the enrolment', () => {
  // The Android app answers "already scanning" while a cancelled capture
  // unwinds. That used to end the enrolment with an error for 6 s.
  const run = enrolment.slice(enrolment.indexOf('const run = async'));
  const busy = run.indexOf('/already scanning/i.test(message)');
  const fatal = run.indexOf('await fail(message ||');
  assert.ok(busy !== -1 && fatal !== -1 && busy < fatal, 'the busy answer must be checked before the capture is failed');
  assert.match(
    run.slice(busy, fatal),
    /busyRetries < FINGERPRINT_ENROLMENT_BUSY_MAX_RETRIES\) \{\s*busyRetries \+= 1;\s*await wait\(FINGERPRINT_ENROLMENT_BUSY_RETRY_MS, signal\);\s*continue;/,
  );
});
