import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { listenAsync } from '../src/http.mjs';
import {
  RETIRED_MQTT_PASSWORD,
  createGatewayServer,
  createRelayStateStore,
  publishSafetyReset,
  startRelayGateway,
} from '../src/relay/gateway.mjs';

const TOKEN = 'secret-token';
const silent = { info() {}, warn() {}, error() {} };

function stateFile() {
  return path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'relay-state-')), 'relay-state.json');
}

function fakePublisher({ connected = true } = {}) {
  const published = [];
  return {
    published,
    connected,
    publish: async (topic, message, options) => {
      if (!connected) {
        throw new Error('MQTT broker is not connected.');
      }
      published.push({ topic, message, retain: options.retain });
    },
  };
}

async function startGateway(publisher, token = TOKEN, options = {}) {
  const server = createGatewayServer({ publisher, token, logger: silent, ...options });
  await listenAsync(server, 0, '127.0.0.1');
  const baseUrl = `http://127.0.0.1:${server.address().port}`;

  const call = async (method, route, { body, headers = {} } = {}) => {
    const response = await fetch(`${baseUrl}${route}`, {
      method,
      headers: { ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}), ...headers },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    return { status: response.status, json: await response.json() };
  };

  return { call, close: () => new Promise((resolve) => server.close(resolve)) };
}

test('gateway health is open, everything else is 404 or token protected', async () => {
  const gateway = await startGateway(fakePublisher());
  try {
    const health = await gateway.call('GET', '/health');
    assert.equal(health.status, 200);
    assert.deepEqual(health.json, { success: true, status: 'ok', mqtt_connected: true });

    assert.equal((await gateway.call('GET', '/unlock')).status, 404);
    assert.equal((await gateway.call('POST', '/other', { body: {} })).status, 404);

    const noToken = await gateway.call('POST', '/unlock', { body: {} });
    assert.equal(noToken.status, 401);
    assert.equal(noToken.json.message, 'Unauthorized.');
  } finally {
    await gateway.close();
  }
});

test('gateway unlock pulses OFF ON OFF and accepts both token header styles', async () => {
  const publisher = fakePublisher();
  const gateway = await startGateway(publisher);
  try {
    const bearer = await gateway.call('POST', '/unlock', {
      headers: { Authorization: `Bearer ${TOKEN}` },
      body: { topic_prefix: '/dingtian/relay100', channel: 2, pulse_ms: 100 },
    });
    assert.equal(bearer.status, 200);
    assert.equal(bearer.json.success, true);
    assert.equal(bearer.json.topic, '/dingtian/relay100/in/r2');
    assert.equal(bearer.json.final_state, 'OFF');
    assert.deepEqual(publisher.published.map((entry) => [entry.topic, entry.message, entry.retain]), [
      ['/dingtian/relay100/in/r2', 'OFF', false],
      ['/dingtian/relay100/in/r2', 'ON', false],
      ['/dingtian/relay100/in/r2', 'OFF', false],
    ]);

    const headerToken = await gateway.call('POST', '/unlock', {
      headers: { 'X-Relay-Gateway-Token': TOKEN },
      body: { topic: '/dingtian/relay100/in/r1', pulse_ms: 100, contact_mode: 'normally_closed' },
    });
    assert.equal(headerToken.status, 200);
    assert.equal(headerToken.json.final_state, 'ON');
  } finally {
    await gateway.close();
  }
});

test('gateway answers 502 while the broker is disconnected and on bad input', async () => {
  const gateway = await startGateway(fakePublisher({ connected: false }));
  try {
    const offline = await gateway.call('POST', '/unlock', {
      headers: { Authorization: `Bearer ${TOKEN}` },
      body: { pulse_ms: 100 },
    });
    assert.equal(offline.status, 502);
    assert.equal(offline.json.message, 'MQTT broker is not connected.');

    const badChannel = await gateway.call('POST', '/unlock', {
      headers: { Authorization: `Bearer ${TOKEN}` },
      body: { channel: 99, pulse_ms: 100 },
    });
    assert.equal(badChannel.status, 502);
    assert.equal(badChannel.json.message, 'Relay channel must be between 1 and 32.');
  } finally {
    await gateway.close();
  }
});

test('gateway answers 502 when the broker is down even if the caller does not wait for the pulse', async () => {
  // Laravel always sends wait_for_completion:false and logs unlock_success on a 200.
  const gateway = await startGateway(fakePublisher({ connected: false }));
  try {
    const result = await gateway.call('POST', '/unlock', {
      headers: { Authorization: `Bearer ${TOKEN}` },
      body: { pulse_ms: 100, wait_for_completion: false },
    });
    assert.equal(result.status, 502);
    assert.equal(result.json.success, false);
    assert.equal(result.json.message, 'MQTT broker is not connected.');
  } finally {
    await gateway.close();
  }
});

test('gateway without a token, or with the example token, opens nothing', async () => {
  for (const token of ['', 'change-me', ' CHANGE-ME ']) {
    const publisher = fakePublisher();
    const gateway = await startGateway(publisher, token);
    try {
      const anonymous = await gateway.call('POST', '/unlock', { body: { pulse_ms: 100 } });
      assert.equal(anonymous.status, 503);
      assert.match(anonymous.json.message, /RELAY_GATEWAY_TOKEN/);

      // Knowing the example value is not enough either.
      const guessed = await gateway.call('POST', '/unlock', {
        headers: { Authorization: 'Bearer change-me' },
        body: { pulse_ms: 100 },
      });
      assert.equal(guessed.status, 503);
      assert.equal(publisher.published.length, 0);
    } finally {
      await gateway.close();
    }
  }
});

test('gateway without a token accepts unlocks only when told it is a development setup', async () => {
  const publisher = fakePublisher();
  const gateway = await startGateway(publisher, '', { allowNoAuth: true });
  try {
    const result = await gateway.call('POST', '/unlock', { body: { pulse_ms: 100 } });
    assert.equal(result.status, 200);
    assert.equal(publisher.published.length, 3);
  } finally {
    await gateway.close();
  }
});

test('publishSafetyReset forces every configured channel OFF for a normally-open turnstile', async () => {
  const publisher = fakePublisher();
  await publishSafetyReset(publisher, { RELAY_TOPIC_PREFIX: 'dingtian/relay100/', RELAY_RESET_CHANNELS: '1, 3' }, silent);

  assert.deepEqual(publisher.published.map((entry) => [entry.topic, entry.message]), [
    ['/dingtian/relay100/in/r1', 'OFF'],
    ['/dingtian/relay100/in/r3', 'OFF'],
  ]);
});

test('publishSafetyReset leaves a normally-closed turnstile ON, where OFF would hold it open', async () => {
  const publisher = fakePublisher();
  await publishSafetyReset(publisher, { RELAY_RESET_CHANNELS: '1', RELAY_CONTACT_MODE: 'normally_closed' }, silent);

  assert.deepEqual(publisher.published.map((entry) => [entry.topic, entry.message]), [
    ['/dingtian/relay100/in/r1', 'ON'],
  ]);
});

test('the safety reset uses what the last unlock said, and remembers it across a restart', async () => {
  const file = stateFile();
  const publisher = fakePublisher();
  const relayState = createRelayStateStore({ filePath: file, logger: silent });
  const gateway = await startGateway(publisher, TOKEN, { relayState });
  try {
    // Laravel sends the gym's contact mode with every unlock.
    const unlock = await gateway.call('POST', '/unlock', {
      headers: { Authorization: `Bearer ${TOKEN}` },
      body: { topic: '/dingtian/relay100/in/r1', pulse_ms: 100, contact_mode: 'normally_closed', sequence: ['ON', 'OFF', 'ON'] },
    });
    assert.equal(unlock.status, 200);
  } finally {
    await gateway.close();
  }

  // The service restarts: .env still says nothing about the contact mode.
  const afterRestart = createRelayStateStore({ filePath: file, logger: silent });
  const reset = fakePublisher();
  await publishSafetyReset(reset, { RELAY_RESET_CHANNELS: '1' }, silent, afterRestart);

  assert.deepEqual(reset.published.map((entry) => [entry.topic, entry.message]), [
    ['/dingtian/relay100/in/r1', 'ON'],
  ]);
});

test('the safety reset also covers a channel an unlock used that is not in RELAY_RESET_CHANNELS', async () => {
  const relayState = createRelayStateStore({ filePath: stateFile(), logger: silent });
  relayState.remember('/dingtian/relay200/in/r2', 'OFF');

  const publisher = fakePublisher();
  await publishSafetyReset(publisher, { RELAY_RESET_CHANNELS: '1' }, silent, relayState);

  assert.deepEqual(publisher.published.map((entry) => [entry.topic, entry.message]), [
    ['/dingtian/relay100/in/r1', 'OFF'],
    ['/dingtian/relay200/in/r2', 'OFF'],
  ]);
});

test('the relay state never keeps a wildcard topic and warns when a turnstile\'s contact mode flips', () => {
  const file = stateFile();
  const warnings = [];
  const logger = { info() {}, error() {}, warn: (message) => warnings.push(message) };
  const relayState = createRelayStateStore({ filePath: file, logger });

  relayState.remember('/dingtian/+/in/r1', 'ON');
  relayState.remember('/dingtian/relay100/in/#', 'ON');
  relayState.remember('/dingtian/relay 100/in/r1', 'ON');
  assert.deepEqual(relayState.topics(), []);

  relayState.remember('/dingtian/relay100/in/r1', 'OFF');
  assert.equal(warnings.filter((message) => message.includes('disagree about Contact mode')).length, 0);

  // A tablet with an old setting unlocks the same turnstile the other way.
  relayState.remember('/dingtian/relay100/in/r1', 'ON');
  assert.equal(warnings.filter((message) => message.includes('disagree about Contact mode')).length, 1);
  assert.equal(relayState.restingStateFor('/dingtian/relay100/in/r1'), 'ON');

  // A wildcard written into the file by hand is dropped when it is read back.
  fs.writeFileSync(file, JSON.stringify({ resting_states: { '/dingtian/+/in/r1': 'ON', '/dingtian/relay100/in/r1': 'OFF' } }));
  assert.deepEqual(createRelayStateStore({ filePath: file, logger }).topics(), ['/dingtian/relay100/in/r1']);
});

test('the gateway says at start when the broker still has the password the setup script used to give every gym', async () => {
  const errors = [];
  const gateway = await startRelayGateway({
    env: {
      MQTT_URL: 'mqtt://127.0.0.1:1',
      MQTT_USERNAME: 'gym_relay',
      MQTT_PASSWORD: RETIRED_MQTT_PASSWORD,
      MQTT_CONNECT_TIMEOUT_MS: '50',
      MQTT_RECONNECT_MS: '60000',
      RELAY_GATEWAY_HOST: '127.0.0.1',
      RELAY_GATEWAY_PORT: '0',
      RELAY_GATEWAY_TOKEN: 'a-long-random-gateway-token',
    },
    logger: { info() {}, warn() {}, error: (message) => errors.push(message) },
    stateFile: stateFile(),
  });
  await gateway.close();

  assert.equal(errors.filter((message) => message.includes('configure-mosquitto-lan.ps1')).length, 1);
});
