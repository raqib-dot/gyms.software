import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { createEngineServer, parseCaptureTimeoutMs } from '../src/fingerprint/engine.mjs';
import { createEnrollmentStore } from '../src/fingerprint/enrollments.mjs';
import { createMatcher } from '../src/fingerprint/matching.mjs';
import { createServiceLogReader } from '../src/fingerprint/service-logs.mjs';
import { listenAsync } from '../src/http.mjs';

const API_KEY = 'test-key';
const silent = { log() {}, info() {}, warn() {}, error() {}, debug() {} };

function csvTemplate(seed, length = 256) {
  return Array.from({ length }, (_, index) => (index * 7 + seed) % 256).join(',');
}

function fakeScanner({ ready = true } = {}) {
  return {
    initialize() {},
    capture: async () => ({ success: true, template: csvTemplate(1), quality: 85, mode: 'simulation' }),
    verifyFmd: () => null,
    ready,
    mode: ready ? 'simulation' : 'unavailable',
    reason: null,
    version: null,
  };
}

async function startEngine(overrides = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-engine-'));
  const enrollments = createEnrollmentStore({ filePath: path.join(dir, 'enrollments.json'), logger: silent });
  const serviceLogs = createServiceLogReader({ dir, tailBytes: 16 });
  const scanner = overrides.scanner ?? fakeScanner();

  const server = createEngineServer({
    apiKey: API_KEY,
    allowNoAuth: false,
    scanner,
    matcher: createMatcher({ verifyFmd: scanner.verifyFmd, logger: silent }),
    enrollments,
    serviceLogs,
    defaultThreshold: 0.92,
    defaultMargin: 0.08,
    logger: silent,
    ...overrides,
  });

  await listenAsync(server, 0, '127.0.0.1');
  const baseUrl = `http://127.0.0.1:${server.address().port}`;

  const call = async (method, route, { body, auth = true, headers = {} } = {}) => {
    const response = await fetch(`${baseUrl}${route}`, {
      method,
      headers: {
        ...(auth ? { Authorization: `Bearer ${API_KEY}` } : {}),
        ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        ...headers,
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });

    return { status: response.status, json: await response.json() };
  };

  return { server, dir, enrollments, call, close: () => new Promise((resolve) => server.close(resolve)) };
}

test('parseCaptureTimeoutMs clamps seconds into 1..60 and defaults to 30', () => {
  assert.equal(parseCaptureTimeoutMs(undefined), 30000);
  assert.equal(parseCaptureTimeoutMs('abc'), 30000);
  assert.equal(parseCaptureTimeoutMs(0), 1000);
  assert.equal(parseCaptureTimeoutMs(120), 60000);
  assert.equal(parseCaptureTimeoutMs('2.5'), 2500);
});

test('engine hides the root path and requires the API key everywhere else', async () => {
  const engine = await startEngine();
  try {
    assert.equal((await engine.call('GET', '/', { auth: false })).status, 404);
    assert.equal((await engine.call('GET', '/health', { auth: false })).status, 401);
    assert.equal((await engine.call('GET', '/health', { auth: false, headers: { Authorization: 'Bearer wrong' } })).status, 401);

    const health = await engine.call('GET', '/health');
    assert.equal(health.status, 200);
    assert.equal(health.json.status, 'ok');
    assert.equal(health.json.scanner_connected, true);

    assert.equal((await engine.call('GET', '/nope')).status, 404);
  } finally {
    await engine.close();
  }
});

test('engine identifies from request candidates and reports the source', async () => {
  const engine = await startEngine();
  try {
    const probe = csvTemplate(3);
    const result = await engine.call('POST', '/identify', {
      body: {
        gym_id: 29,
        fingerprint_template: probe,
        candidates: [
          { user_id: 7, templates: [csvTemplate(90), probe] },
          { user_id: 8, templates: [csvTemplate(120)] },
        ],
      },
    });

    assert.equal(result.status, 200);
    assert.equal(result.json.identified, true);
    assert.equal(result.json.user_id, 7);
    assert.equal(result.json.best_user_id, 7);
    assert.equal(result.json.second_best_user_id, 8);
    assert.equal(result.json.match_score, 1);
    assert.equal(result.json.threshold, 0.92);
    assert.equal(result.json.margin, 0.08);
    assert.equal(result.json.candidate_source, 'request');

    const debug = await engine.call('POST', '/debug/identify-scores', {
      body: { gym_id: 29, fingerprint_template: probe, candidates: [{ user_id: 7, templates: [probe] }] },
    });
    assert.equal(debug.json.identified, true);
    assert.equal(debug.json.best_user_id, 7);
    assert.equal(debug.json.candidates[0].details.method, 'byte_comparison');

    const missing = await engine.call('POST', '/identify', { body: { gym_id: 29 } });
    assert.equal(missing.status, 400);
  } finally {
    await engine.close();
  }
});

test('engine identifies a gym whose candidates come to more than the old 2 MB', async () => {
  // About 1,200 members with three templates each. At 2 MB every sign-in at such a gym failed.
  const engine = await startEngine();
  try {
    const probe = csvTemplate(3);
    const candidates = Array.from({ length: 1200 }, (_, index) => ({
      user_id: index + 1,
      // Seeds 100..219 never repeat the probe's pattern (seed 3, which repeats every 256).
      templates: [csvTemplate((index % 100) + 100), csvTemplate((index % 100) + 110), csvTemplate((index % 100) + 120)],
    }));
    candidates.push({ user_id: 5000, templates: [probe] });

    const body = { gym_id: 29, fingerprint_template: probe, candidates };
    assert.ok(Buffer.byteLength(JSON.stringify(body)) > 2_000_000);

    const result = await engine.call('POST', '/identify', { body });
    assert.equal(result.status, 200);
    assert.equal(result.json.best_user_id, 5000);
  } finally {
    await engine.close();
  }
});

test('engine answers 413 with a reason for a body over its limit instead of dropping the connection', async () => {
  const engine = await startEngine({ identifyBodyLimitBytes: 4096 });
  try {
    const candidates = Array.from({ length: 20 }, (_, index) => ({ user_id: index + 1, templates: [csvTemplate(index)] }));

    const result = await engine.call('POST', '/identify', {
      body: { gym_id: 29, fingerprint_template: csvTemplate(1), candidates },
    });
    assert.equal(result.status, 413);
    assert.equal(result.json.success, false);
    assert.equal(result.json.error, 'Request body too large.');

    // The engine is still answering afterwards.
    assert.equal((await engine.call('GET', '/health')).status, 200);
  } finally {
    await engine.close();
  }
});

test('engine logs how big an identify request was and how long matching took, and warns near the limit', async () => {
  const decisions = [];
  const warnings = [];
  const logger = {
    ...silent,
    log: (message, details) => {
      if (String(message).includes('Identification decision')) {
        decisions.push(details);
      }
    },
    warn: (message) => warnings.push(message),
  };
  const engine = await startEngine({ identifyBodyLimitBytes: 8192, logger });
  try {
    const probe = csvTemplate(3, 64);
    const small = { gym_id: 29, fingerprint_template: probe, candidates: [{ user_id: 7, templates: [probe] }] };
    assert.equal((await engine.call('POST', '/identify', { body: small })).status, 200);
    assert.equal(decisions[0].bodyBytes, Buffer.byteLength(JSON.stringify(small)));
    assert.equal(typeof decisions[0].scoringMs, 'number');
    assert.deepEqual(warnings, []);

    // Over half the limit: still answered, and the log says the gym is getting close.
    const candidates = Array.from({ length: 20 }, (_, index) => ({ user_id: index + 1, templates: [csvTemplate(index + 100, 64)] }));
    const large = { gym_id: 29, fingerprint_template: probe, candidates };
    assert.ok(Buffer.byteLength(JSON.stringify(large)) > 4096);
    assert.equal((await engine.call('POST', '/identify', { body: large })).status, 200);
    assert.equal(warnings.length, 1);
    assert.match(warnings[0], /more than half/);

    // Not repeated on every sign-in.
    assert.equal((await engine.call('POST', '/identify', { body: large })).status, 200);
    assert.equal(warnings.length, 1);
  } finally {
    await engine.close();
  }
});

test('engine falls back to enrollments.json when no candidates are sent', async () => {
  const engine = await startEngine();
  try {
    const probe = csvTemplate(5);
    engine.enrollments.save({ gyms: { 29: { users: { 42: { templates: [probe] } } } } });

    const identify = await engine.call('POST', '/identify', { body: { gym_id: 29, fingerprint_template: probe } });
    assert.equal(identify.json.identified, true);
    assert.equal(identify.json.user_id, 42);
    assert.equal(identify.json.candidate_source, 'enrollments.json');

    const verify = await engine.call('POST', '/verify', {
      body: { gym_id: 29, enrollment_id: 'enroll:29:42', fingerprint_template: probe },
    });
    assert.equal(verify.json.verified, true);
    assert.equal(verify.json.match_score, 1);

    const unknown = await engine.call('POST', '/verify', {
      body: { gym_id: 29, enrollment_id: 'enroll:29:99', fingerprint_template: probe },
    });
    assert.equal(unknown.json.verified, false);
    assert.equal(unknown.json.match_score, 0);
  } finally {
    await engine.close();
  }
});

test('engine verifies against enrolled_templates sent in the request', async () => {
  const engine = await startEngine();
  try {
    const probe = csvTemplate(9);

    const match = await engine.call('POST', '/verify', {
      body: { gym_id: 1, enrolled_templates: [csvTemplate(50), probe], fingerprint_template: probe },
    });
    assert.equal(match.json.verified, true);
    assert.equal(match.json.candidate_source, 'request');
    // Laravel derives its enrollment floor from these, so /verify must report both.
    assert.equal(match.json.threshold, 0.92);
    assert.equal(match.json.margin, 0.08);

    const empty = await engine.call('POST', '/verify', {
      body: { gym_id: 1, enrolled_templates: [], fingerprint_template: probe },
    });
    assert.equal(empty.json.verified, false);

    const invalid = await engine.call('POST', '/verify', { body: { gym_id: 1, fingerprint_template: probe } });
    assert.equal(invalid.status, 400);
  } finally {
    await engine.close();
  }
});

test('engine enroll acknowledges without persisting and capture proxies the scanner', async () => {
  const engine = await startEngine();
  try {
    const enroll = await engine.call('POST', '/enroll', { body: { gym_id: 29, user_id: 7, fingerprint_template: 'abc' } });
    assert.deepEqual(enroll.json, { success: true, enrollment_id: 'enroll:29:7', quality_score: null, persisted: false });

    assert.equal((await engine.call('POST', '/enroll', { body: { gym_id: 29 } })).status, 400);

    const capture = await engine.call('POST', '/capture', { body: { timeout: 5 } });
    assert.equal(capture.status, 200);
    assert.equal(capture.json.success, true);
    assert.equal(capture.json.mode, 'simulation');
    assert.equal(capture.json.quality_score, 85);
    assert.equal(capture.json.timeout, 5);
  } finally {
    await engine.close();
  }
});

test('engine returns 503 when the scanner cannot capture', async () => {
  const scanner = fakeScanner({ ready: false });
  scanner.capture = async () => { throw new Error('Fingerprint scanner is not ready'); };
  const engine = await startEngine({ scanner });
  try {
    const capture = await engine.call('POST', '/capture', { body: {} });
    assert.equal(capture.status, 503);
    assert.equal(capture.json.error, 'Fingerprint scanner is not ready');
  } finally {
    await engine.close();
  }
});

test('engine cleanup and reset rewrite enrollments.json', async () => {
  const engine = await startEngine();
  try {
    engine.enrollments.save({ gyms: { 29: { users: { 1: { templates: ['a'] }, 2: { templates: ['b'] }, 3: { templates: ['c'] } } } } });

    const cleanup = await engine.call('POST', '/cleanup/orphaned-enrollments', { body: { gym_id: 29, keep_user_ids: [2, '3', 0, 'x'] } });
    assert.equal(cleanup.json.success, true);
    assert.equal(cleanup.json.removed_count, 1);
    assert.deepEqual(cleanup.json.removed_user_ids_sample, [1]);
    assert.equal(cleanup.json.remaining_count, 2);
    assert.deepEqual(Object.keys(engine.enrollments.usersOf(29)), ['2', '3']);

    const reset = await engine.call('POST', '/reset/enrollments', { body: { gym_id: 29 } });
    assert.deepEqual(reset.json, { success: true, gym_id: 29, removed_count: 2, remaining_count: 0 });
    assert.deepEqual(engine.enrollments.usersOf(29), {});

    assert.equal((await engine.call('POST', '/reset/enrollments', { body: {} })).status, 400);
  } finally {
    await engine.close();
  }
});

test('engine lists and reads fingerprint log files with tail, offset and full modes', async () => {
  const engine = await startEngine();
  try {
    const file = 'fingerprint-service-2026-09-05.log';
    fs.writeFileSync(path.join(engine.dir, file), 'line-one\nline-two\nline-three\n');
    fs.writeFileSync(path.join(engine.dir, 'kiosk-service-2026-09-05.log'), 'relay\n');

    const list = await engine.call('GET', '/logs');
    assert.deepEqual(list.json.files.map((entry) => entry.file), [file]);
    assert.equal(list.json.log_dir, engine.dir);

    const tail = await engine.call('GET', `/logs/read?file=${file}`);
    assert.equal(tail.json.truncated, true);
    assert.equal(tail.json.content, '-two\nline-three\n');
    assert.equal(tail.json.next_offset, 29);

    const fromOffset = await engine.call('GET', `/logs/read?file=${file}&offset=9`);
    assert.equal(fromOffset.json.content, 'line-two\nline-three\n');
    assert.equal(fromOffset.json.from_offset, 9);
    assert.equal(fromOffset.json.truncated, false);

    const full = await engine.call('GET', `/logs/read?file=${file}&full=1`);
    assert.equal(full.json.content, 'line-one\nline-two\nline-three\n');

    assert.equal((await engine.call('GET', '/logs/read?file=../secret.log')).status, 400);
    assert.equal((await engine.call('GET', '/logs/read?file=fingerprint-service-2020-01-01.log')).status, 404);
    assert.equal((await engine.call('GET', '/logs/read?file=kiosk-service-2026-09-05.log')).status, 400);
  } finally {
    await engine.close();
  }
});
