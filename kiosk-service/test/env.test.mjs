import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { envFlag, envFloat, envInt, envString, loadDotEnvFile, loadEnvironment } from '../src/env.mjs';

test('loadDotEnvFile treats an empty existing value as unset', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-env-'));
  const envFile = path.join(dir, '.env');
  fs.writeFileSync(envFile, 'FINGERPRINT_ENGINE_API_KEY=from-file\n');

  const env = { FINGERPRINT_ENGINE_API_KEY: '   ' };
  const loaded = loadDotEnvFile(envFile, env);

  assert.deepEqual(loaded, ['FINGERPRINT_ENGINE_API_KEY']);
  assert.equal(env.FINGERPRINT_ENGINE_API_KEY, 'from-file');
});

test('loadDotEnvFile skips comments, blanks, malformed lines and invalid keys', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-env-'));
  const envFile = path.join(dir, '.env');
  fs.writeFileSync(envFile, [
    '# comment',
    '',
    'no-equals-sign',
    '=missing-key',
    '9BAD=starts-with-digit',
    "MQTT_PASSWORD='quoted value'",
  ].join('\n'));

  const env = {};
  assert.deepEqual(loadDotEnvFile(envFile, env), ['MQTT_PASSWORD']);
  assert.equal(env.MQTT_PASSWORD, 'quoted value');
});

test('loadDotEnvFile returns nothing for a missing file', () => {
  assert.deepEqual(loadDotEnvFile(path.join(os.tmpdir(), 'does-not-exist', '.env'), {}), []);
});

test('loadEnvironment reads the app .env before the parent .env', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-root-'));
  const appRoot = path.join(root, 'kiosk-service');
  fs.mkdirSync(appRoot);
  fs.writeFileSync(path.join(appRoot, '.env'), 'RELAY_GATEWAY_PORT=9000\nSHARED=app\n');
  fs.writeFileSync(path.join(root, '.env'), 'SHARED=parent\nBIOMETRIC_MATCH_THRESHOLD=0.9\n');

  const env = {};
  const loaded = loadEnvironment({ env, appRoot, logger: { info() {} } });

  assert.equal(env.RELAY_GATEWAY_PORT, '9000');
  assert.equal(env.SHARED, 'app');
  assert.equal(env.BIOMETRIC_MATCH_THRESHOLD, '0.9');
  assert.deepEqual(loaded.map((entry) => entry.keys), [['RELAY_GATEWAY_PORT', 'SHARED'], ['BIOMETRIC_MATCH_THRESHOLD']]);
});

test('typed env readers fall back on blank or invalid values', () => {
  const env = {
    FLAG_ON: 'yes',
    FLAG_OFF: '0',
    FLAG_BLANK: '',
    INT_OK: ' 8787 ',
    INT_BAD: 'eighty',
    FLOAT_OK: '0.92',
    STRING_BLANK: '   ',
  };

  assert.equal(envFlag('FLAG_ON', false, env), true);
  assert.equal(envFlag('FLAG_OFF', true, env), false);
  assert.equal(envFlag('FLAG_BLANK', true, env), true);
  assert.equal(envFlag('FLAG_MISSING', false, env), false);
  assert.equal(envInt('INT_OK', 1, env), 8787);
  assert.equal(envInt('INT_BAD', 1, env), 1);
  assert.equal(envFloat('FLOAT_OK', 0, env), 0.92);
  assert.equal(envString('STRING_BLANK', 'fallback', env), 'fallback');
});
