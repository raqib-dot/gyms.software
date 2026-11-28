import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { createFileLogger, isLogFileName, logFileName } from '../src/logger.mjs';

const silent = { log() {}, info() {}, warn() {}, error() {}, debug() {} };

test('isLogFileName only accepts bare daily file names for the given component', () => {
  assert.equal(isLogFileName('fingerprint-service', 'fingerprint-service-2026-09-05.log'), true);
  assert.equal(isLogFileName('fingerprint-service', 'kiosk-service-2026-09-05.log'), false);
  assert.equal(isLogFileName('fingerprint-service', '../fingerprint-service-2026-09-05.log'), false);
  assert.equal(isLogFileName('fingerprint-service', 'fingerprint-service-2026-09-05.log.bak'), false);
  assert.equal(isLogFileName('fingerprint-service', ''), false);
});

test('createFileLogger writes timestamped lines to a per-component daily file', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-logs-'));
  const fixed = new Date(2026, 8, 5, 14, 30, 15, 7);
  const logger = createFileLogger({ name: 'kiosk-service', dir, output: silent, now: () => fixed });

  logger.info('[relay] MQTT connected');
  logger.error('boom', { code: 1 });

  const file = path.join(dir, logFileName('kiosk-service', fixed));
  assert.equal(fs.existsSync(file), true);

  // Two entries; the object argument is pretty-printed over three lines, as before the merge.
  const entries = fs.readFileSync(file, 'utf8').split(/^(?=\[2026-09-05 )/m).filter(Boolean);
  assert.equal(entries.length, 2);
  assert.match(entries[0], /^\[2026-09-05 14:30:15\.007 [+-]\d{2}:\d{2}\] \[INFO\] \[relay\] MQTT connected\n$/);
  assert.match(entries[1], /^\[2026-09-05 14:30:15\.007 [+-]\d{2}:\d{2}\] \[ERROR\] boom \{\n {2}"code": 1\n\}\n$/);
});

test('createFileLogger prunes only its own files past the retention window', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-logs-'));
  const old = new Date(Date.now() - (40 * 24 * 60 * 60 * 1000));
  const staleOwn = path.join(dir, 'kiosk-service-2026-01-01.log');
  const staleOther = path.join(dir, 'fingerprint-service-2026-01-01.log');
  fs.writeFileSync(staleOwn, 'old\n');
  fs.writeFileSync(staleOther, 'old\n');
  fs.utimesSync(staleOwn, old, old);
  fs.utimesSync(staleOther, old, old);

  const logger = createFileLogger({ name: 'kiosk-service', dir, retentionDays: 30, output: silent });
  logger.log('new line');

  assert.equal(fs.existsSync(staleOwn), false);
  assert.equal(fs.existsSync(staleOther), true);
});
