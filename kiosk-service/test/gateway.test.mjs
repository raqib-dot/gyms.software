import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { loadDotEnvFile } from '../src/env.mjs';
import {
  RETIRED_MQTT_PASSWORD,
  buildUnlockSequence,
  handleUnlockRequest,
  mqttPasswordProblem,
} from '../src/relay/gateway.mjs';

test('buildUnlockSequence returns a normally-open dry-contact pulse', () => {
  assert.deepEqual(buildUnlockSequence('normally_open'), ['OFF', 'ON', 'OFF']);
});

test('buildUnlockSequence returns a normally-closed dry-contact pulse', () => {
  assert.deepEqual(buildUnlockSequence('normally_closed'), ['ON', 'OFF', 'ON']);
});

test('handleUnlockRequest publishes an OFF ON OFF pulse without retain', async () => {
  const publishes = [];
  const sleeps = [];

  const result = await handleUnlockRequest(
    {
      topic: '/dingtian/relay100/in/r1',
      pulse_ms: 1000,
      contact_mode: 'normally_open',
      retain: false,
      sequence: ['OFF', 'ON', 'OFF'],
    },
    {
      publish: async (topic, message, options) => {
        publishes.push({ topic, message, options });
      },
      sleep: async (ms) => {
        sleeps.push(ms);
      },
    },
  );

  assert.equal(result.success, true);
  assert.equal(result.final_state, 'OFF');
  assert.deepEqual(
    publishes.map((publish) => [publish.topic, publish.message, publish.options.retain]),
    [
      ['/dingtian/relay100/in/r1', 'OFF', false],
      ['/dingtian/relay100/in/r1', 'ON', false],
      ['/dingtian/relay100/in/r1', 'OFF', false],
    ],
  );
  assert.deepEqual(sleeps, [1000]);
});

test('handleUnlockRequest logs each MQTT publish command', async () => {
  const logs = [];

  await handleUnlockRequest(
    {
      topic: '/dingtian/relay100/in/r1',
      pulse_ms: 100,
      contact_mode: 'normally_open',
    },
    {
      publish: async () => {},
      sleep: async () => {},
      logger: {
        info: (message) => logs.push(message),
      },
    },
  );

  assert.deepEqual(logs, [
    '[relay] MQTT publish topic=/dingtian/relay100/in/r1 message=OFF qos=0 retain=false',
    '[relay] MQTT publish topic=/dingtian/relay100/in/r1 message=ON qos=0 retain=false',
    '[relay] MQTT publish topic=/dingtian/relay100/in/r1 message=OFF qos=0 retain=false',
  ]);
});

test('handleUnlockRequest can acknowledge before the pulse sleep completes', async () => {
  const result = await Promise.race([
    handleUnlockRequest(
      {
        topic: '/dingtian/relay100/in/r1',
        pulse_ms: 1000,
        wait_for_completion: false,
      },
      {
        publish: async () => {},
        sleep: async () => {
          await new Promise(() => {});
        },
        logger: {
          error: () => {},
        },
      },
    ),
    new Promise((resolve) => setTimeout(() => resolve({ success: false, timed_out: true }), 25)),
  ]);

  assert.equal(result.success, true);
  assert.equal(result.accepted, true);
});

test('handleUnlockRequest that does not wait still fails when the first publish fails', async () => {
  const published = [];

  await assert.rejects(
    handleUnlockRequest(
      { topic: '/dingtian/relay100/in/r1', pulse_ms: 100, wait_for_completion: false },
      {
        publish: async (topic, message) => {
          published.push(message);
          throw new Error('MQTT broker is not connected.');
        },
        sleep: async () => {},
        logger: { info() {}, error() {} },
      },
    ),
    /MQTT broker is not connected/,
  );

  // Nothing after the failed first message was attempted.
  assert.deepEqual(published, ['OFF']);
});

test('handleUnlockRequest notes where the relay rests for the safety reset', async () => {
  const remembered = [];

  await handleUnlockRequest(
    { topic: '/dingtian/relay100/in/r2', pulse_ms: 100, contact_mode: 'normally_closed' },
    {
      publish: async () => {},
      sleep: async () => {},
      rememberRestingState: (topic, state) => remembered.push([topic, state]),
    },
  );

  assert.deepEqual(remembered, [['/dingtian/relay100/in/r2', 'ON']]);
});

test('an unlock to a wildcard topic publishes nothing and is not kept for the safety reset', async () => {
  const published = [];
  const remembered = [];
  const dependencies = {
    publish: async (topic, message) => published.push([topic, message]),
    sleep: async () => {},
    rememberRestingState: (topic, state) => remembered.push([topic, state]),
  };

  // Mosquitto drops a client that publishes to a wildcard, and the reset would do it again on every connect.
  for (const body of [{ topic: '/dingtian/+/in/r1' }, { topic: '/dingtian/relay100/in/#' }, { topic_prefix: '/dingtian/relay+', channel: 1 }]) {
    await assert.rejects(handleUnlockRequest({ pulse_ms: 100, ...body }, dependencies), /cannot contain \+, #/);
  }

  assert.deepEqual(published, []);
  assert.deepEqual(remembered, []);
});

test('an unlock the broker never took is not kept for the safety reset', async () => {
  const remembered = [];

  await assert.rejects(handleUnlockRequest(
    { topic: '/dingtian/relay100/in/r1', pulse_ms: 100, contact_mode: 'normally_closed' },
    {
      publish: async () => {
        throw new Error('MQTT broker is not connected.');
      },
      sleep: async () => {},
      rememberRestingState: (topic, state) => remembered.push([topic, state]),
    },
  ));

  assert.deepEqual(remembered, []);
});

test('the broker password old copies of the setup script gave every gym is reported', () => {
  assert.match(mqttPasswordProblem(RETIRED_MQTT_PASSWORD), /configure-mosquitto-lan\.ps1/);
  assert.equal(mqttPasswordProblem('a-new-random-password'), null);
  assert.equal(mqttPasswordProblem(undefined), null);
});

test('loadDotEnvFile loads relay gateway settings without overriding existing env', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'relay-env-'));
  const envFile = path.join(dir, '.env');
  const env = {
    RELAY_GATEWAY_TOKEN: 'already-set',
  };

  fs.writeFileSync(envFile, [
    '# relay gateway',
    'RELAY_GATEWAY_HOST=0.0.0.0',
    'RELAY_GATEWAY_PORT=8787',
    'RELAY_GATEWAY_TOKEN=from-file',
    'MQTT_USERNAME="gym_relay"',
  ].join('\n'));

  const loaded = loadDotEnvFile(envFile, env);

  assert.deepEqual(loaded, ['RELAY_GATEWAY_HOST', 'RELAY_GATEWAY_PORT', 'MQTT_USERNAME']);
  assert.equal(env.RELAY_GATEWAY_HOST, '0.0.0.0');
  assert.equal(env.RELAY_GATEWAY_PORT, '8787');
  assert.equal(env.RELAY_GATEWAY_TOKEN, 'already-set');
  assert.equal(env.MQTT_USERNAME, 'gym_relay');
});
