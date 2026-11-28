import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';

import { APP_ROOT, envFlag, envInt, envString } from '../env.mjs';
import { closeAsync, listenAsync, readJsonBody, sendJson } from '../http.mjs';

const DEFAULT_TOPIC_PREFIX = '/dingtian/relay100';
const DEFAULT_CHANNEL = 1;
const DEFAULT_PULSE_MS = 1000;
const DEFAULT_GATEWAY_HOST = '0.0.0.0';
const DEFAULT_GATEWAY_PORT = 8787;
const DEFAULT_CONNECT_TIMEOUT_MS = 5000;
const REQUEST_BODY_LIMIT_BYTES = 32_768;
const MQTT_ERROR_LOG_INTERVAL_MS = 60_000;
const MAX_REMEMBERED_TOPICS = 32;

// The example value from .env.example and the old Laravel default. A gateway that listens
// on the LAN must not open the turnstile for whoever knows the example.
const PLACEHOLDER_TOKENS = new Set(['change-me', 'changeme', '<relay_gateway_token>']);

// The broker password old copies of scripts/configure-mosquitto-lan.ps1 gave every gym.
// The script now makes a new one each time; a PC still using this one is told so at start.
export const RETIRED_MQTT_PASSWORD = 'TKJ3SVFcAPvslUrEzXaMht75N0f1IkmY';

// A topic the gateway will keep in relay-state.json and publish on every reconnect:
// printable ASCII starting with /, and none of the MQTT wildcards (Mosquitto drops a
// client that publishes to one).
const REMEMBERABLE_TOPIC = /^\/[\x21-\x7E]{1,255}$/;

export function buildUnlockSequence(contactMode = 'normally_open') {
  return contactMode === 'normally_closed'
    ? ['ON', 'OFF', 'ON']
    : ['OFF', 'ON', 'OFF'];
}

/** Where a relay sits while the turnstile is locked: OFF, or ON for normally-closed wiring. */
export function restingStateFor(contactMode) {
  const mode = String(contactMode ?? '').trim().toLowerCase();

  return buildUnlockSequence(mode === 'normally_closed' ? 'normally_closed' : 'normally_open').at(-1);
}

/** Why a gateway token cannot be used, or null when it can. */
export function gatewayTokenProblem(token) {
  const value = String(token ?? '').trim();
  if (value === '') {
    return 'No gateway token is set on this PC. Set RELAY_GATEWAY_TOKEN in .env to a long random value and put the same value in Settings > Access.';
  }
  if (PLACEHOLDER_TOKENS.has(value.toLowerCase())) {
    return 'The gateway token on this PC is still the example value. Set RELAY_GATEWAY_TOKEN in .env to a long random value and put the same value in Settings > Access.';
  }

  return null;
}

/** Why the broker password in .env is a risk, or null. */
export function mqttPasswordProblem(password) {
  if (String(password ?? '') === RETIRED_MQTT_PASSWORD) {
    return 'MQTT_PASSWORD is the password old copies of scripts/configure-mosquitto-lan.ps1 gave every gym, '
      + 'so anyone on this network who knows it can open the turnstile through the broker. '
      + 'Run the script again to make a new one, then put it in .env and in the relay board\'s MQTT settings.';
  }

  return null;
}

/** Whether a topic may be kept for the safety reset. */
export function isRememberableTopic(topic) {
  return isPublishableTopic(topic) && REMEMBERABLE_TOPIC.test(topic);
}

export async function handleUnlockRequest(body, dependencies) {
  const publish = dependencies?.publish;
  const sleep = dependencies?.sleep ?? delay;
  const logger = dependencies?.logger;
  const rememberRestingState = dependencies?.rememberRestingState;

  if (typeof publish !== 'function') {
    throw new Error('MQTT publish dependency is required.');
  }

  const topic = resolveCommandTopic(body);
  const pulseMs = normalizePulseMs(body?.pulse_ms);
  const sequence = normalizeSequence(body?.sequence, body?.contact_mode);
  const qos = normalizeQos(body?.qos);
  const waitForCompletion = body?.wait_for_completion !== false;

  const steps = { topic, pulseMs, sequence, qos, publish, sleep, logger };

  // The first message goes out before we answer, even when the caller does not wait for
  // the whole pulse. With the broker down it fails here, so the caller hears 502 and
  // records a failed unlock, instead of a success for a turnstile that never moved.
  await publishUnlockSequence({ ...steps, from: 0, to: 1 });

  // The last message of the pulse is where this relay rests while the turnstile is locked.
  // Only an unlock request says whether the wiring is normally open or normally closed, so
  // note it for the safety reset that runs after a restart or a broker reconnect. Only
  // once the broker has taken a message on this topic, so a topic that goes nowhere is
  // not kept and republished on every connect.
  rememberRestingState?.(topic, sequence.at(-1));

  const pulse = publishUnlockSequence({ ...steps, from: 1, to: sequence.length });

  if (!waitForCompletion) {
    pulse
      .then(() => {
        logger?.info?.(`[relay] Unlock complete topic=${topic} pulse_ms=${pulseMs} final_state=${sequence.at(-1)}`);
      })
      .catch((error) => {
        logger?.error?.(`[relay] Async unlock failed: ${messageOf(error)}`);
      });

    return {
      success: true,
      accepted: true,
      topic,
      pulse_ms: pulseMs,
      final_state: sequence.at(-1),
      retain: false,
    };
  }

  await pulse;

  return {
    success: true,
    topic,
    pulse_ms: pulseMs,
    final_state: sequence.at(-1),
    retain: false,
  };
}

async function publishUnlockSequence({ topic, pulseMs, sequence, qos, publish, sleep, logger, from, to }) {
  for (let index = from; index < to; index++) {
    const message = sequence[index];
    logger?.info?.(`[relay] MQTT publish topic=${topic} message=${message} qos=${qos} retain=false`);
    await publish(topic, message, {
      qos,
      retain: false,
    });

    if (index === 1) {
      await sleep(pulseMs);
    }
  }
}

/**
 * Connect to the MQTT broker and return a publisher.
 *
 * The connection is kept alive by the mqtt client itself (it reconnects every
 * MQTT_RECONNECT_MS). While the broker is unreachable, `publish` rejects straight away
 * instead of queueing, so an unlock is never replayed on the turnstile minutes later.
 */
export async function createMqttPublisher(config = process.env, logger = console) {
  const mqtt = await import('mqtt');
  const brokerUrl = config.MQTT_URL
    ?? `mqtt://${config.MQTT_HOST ?? '127.0.0.1'}:${config.MQTT_PORT ?? '1883'}`;

  logger?.info?.(`[relay] MQTT connecting broker=${brokerUrl}`);

  const client = mqtt.default.connect(brokerUrl, {
    username: config.MQTT_USERNAME || undefined,
    password: config.MQTT_PASSWORD || undefined,
    clientId: config.MQTT_CLIENT_ID || `gym-software-kiosk-relay-${process.pid}`,
    reconnectPeriod: Number(config.MQTT_RECONNECT_MS ?? 1000),
    clean: true,
  });

  let wasConnected = false;
  let lastErrorMessage = null;
  let lastErrorLoggedAt = 0;

  client.on('connect', () => {
    wasConnected = true;
    lastErrorMessage = null;
    logger?.info?.('[relay] MQTT connected');
  });

  client.on('close', () => {
    if (wasConnected) {
      wasConnected = false;
      logger?.warn?.('[relay] MQTT connection lost; unlock requests fail until the broker is back');
    }
  });

  client.on('error', (error) => {
    const message = messageOf(error);
    const now = Date.now();
    if (message !== lastErrorMessage || now - lastErrorLoggedAt >= MQTT_ERROR_LOG_INTERVAL_MS) {
      logger?.error?.(`[relay] MQTT error: ${message}`);
      lastErrorMessage = message;
      lastErrorLoggedAt = now;
    }
  });

  return {
    get connected() {
      return client.connected;
    },
    publish(topic, message, options = {}) {
      if (!client.connected) {
        return Promise.reject(new Error('MQTT broker is not connected.'));
      }

      return new Promise((resolve, reject) => {
        client.publish(topic, message, {
          qos: normalizeQos(options.qos),
          retain: false,
        }, (error) => {
          if (error) {
            reject(error);
            return;
          }

          resolve();
        });
      });
    },
    onConnect(handler) {
      client.on('connect', handler);
    },
    waitForConnection(timeoutMs) {
      if (client.connected) {
        return Promise.resolve(true);
      }

      return new Promise((resolve) => {
        const timeout = setTimeout(() => {
          client.off('connect', onConnect);
          resolve(false);
        }, timeoutMs);

        const onConnect = () => {
          clearTimeout(timeout);
          resolve(true);
        };

        client.once('connect', onConnect);
      });
    },
    end() {
      client.end();
    },
  };
}

/**
 * The gateway's HTTP server.
 *
 * `token` must be a real value: with no token, or the example `change-me`, every unlock
 * is refused (503), because the gateway listens on the LAN and anyone there could open the
 * turnstile with no check-in and nothing recorded. `allowNoAuth` switches the check off
 * for development only.
 */
export function createGatewayServer({ publisher, token, logger = console, relayState = null, allowNoAuth = false }) {
  const tokenProblem = allowNoAuth ? null : gatewayTokenProblem(token);

  return http.createServer(async (request, response) => {
    try {
      if (request.method === 'GET' && request.url === '/health') {
        sendJson(response, 200, { success: true, status: 'ok', mqtt_connected: publisher.connected ?? null });
        return;
      }

      if (request.method !== 'POST' || request.url !== '/unlock') {
        sendJson(response, 404, { success: false, message: 'Not found.' });
        return;
      }

      if (tokenProblem !== null) {
        logger?.error?.(`[relay] Unlock refused from ${request.socket.remoteAddress ?? 'unknown'}: ${tokenProblem}`);
        sendJson(response, 503, { success: false, message: tokenProblem });
        return;
      }

      if (!allowNoAuth && !isAuthorized(request, token)) {
        logger?.warn?.(`[relay] Unauthorized unlock request from ${request.socket.remoteAddress ?? 'unknown'}`);
        sendJson(response, 401, { success: false, message: 'Unauthorized.' });
        return;
      }

      logger?.info?.(`[relay] Unlock request received from ${request.socket.remoteAddress ?? 'unknown'}`);
      const body = await readJsonBody(request, REQUEST_BODY_LIMIT_BYTES);
      const result = await handleUnlockRequest(body, {
        publish: (topic, message, options) => publisher.publish(topic, message, options),
        rememberRestingState: relayState ? (topic, state) => relayState.remember(topic, state) : undefined,
        logger,
      });
      logger?.info?.(
        result.accepted
          ? `[relay] Unlock accepted topic=${result.topic} pulse_ms=${result.pulse_ms} final_state=${result.final_state}`
          : `[relay] Unlock complete topic=${result.topic} pulse_ms=${result.pulse_ms} final_state=${result.final_state}`,
      );

      sendJson(response, 200, result);
    } catch (error) {
      logger?.error?.(`[relay] Unlock failed: ${messageOf(error)}`);
      sendJson(response, 502, {
        success: false,
        message: error instanceof Error ? error.message : 'Relay gateway error.',
      });
    }
  });
}

/**
 * Put every relay channel back to its locked state so the turnstile starts (and stays) locked.
 *
 * Locked is OFF for a normally-open turnstile and ON for a normally-closed one, where OFF
 * is the unlock signal. Sending OFF to both held a normally-closed entrance open after
 * every restart and broker blip until the next sign-in. So each channel gets, in order:
 * the resting state the last unlock request on it used (kept in `relayState`), else
 * RELAY_CONTACT_MODE from .env, else normally open. Channels an unlock has used are reset
 * too, even when they are not in RELAY_RESET_CHANNELS.
 */
export async function publishSafetyReset(publisher, config = process.env, logger = console, relayState = null) {
  const topicPrefix = normalizeTopicPrefix(config.RELAY_TOPIC_PREFIX ?? DEFAULT_TOPIC_PREFIX);
  const channels = String(config.RELAY_RESET_CHANNELS ?? config.RELAY_CHANNEL ?? DEFAULT_CHANNEL)
    .split(',')
    .map((channel) => normalizeChannel(channel));
  const fallback = restingStateFor(config.RELAY_CONTACT_MODE);

  const topics = channels.map((channel) => `${topicPrefix}/in/r${channel}`);
  for (const topic of relayState?.topics() ?? []) {
    if (!topics.includes(topic)) {
      topics.push(topic);
    }
  }

  for (const topic of topics) {
    if (!isPublishableTopic(topic)) {
      logger?.error?.(`[relay] Safety reset skipped ${JSON.stringify(topic)}: a relay topic cannot contain +, # or a NUL character. Check RELAY_TOPIC_PREFIX.`);
      continue;
    }
    const message = relayState?.restingStateFor(topic) ?? fallback;
    logger?.info?.(`[relay] Safety reset topic=${topic} message=${message} retain=false`);
    await publisher.publish(topic, message, {
      qos: normalizeQos(config.MQTT_QOS),
      retain: false,
    });
  }
}

/**
 * The locked state of each relay channel, as the last unlock request on it said.
 *
 * Kept in a small JSON file so a PC that restarts before the first sign-in of the day
 * still resets a normally-closed turnstile to ON. Written only when a value changes.
 */
export function createRelayStateStore({ filePath = null, logger = console } = {}) {
  let states = readRelayStates(filePath, logger);

  return {
    topics() {
      return Object.keys(states);
    },
    restingStateFor(topic) {
      return states[topic] ?? null;
    },
    remember(topic, state) {
      if ((state !== 'ON' && state !== 'OFF') || states[topic] === state) {
        return;
      }
      if (!isRememberableTopic(topic)) {
        logger?.warn?.(`[relay] Not remembering the locked state of ${JSON.stringify(String(topic).slice(0, 300))}: not a topic the safety reset can publish to.`);
        return;
      }
      if (!(topic in states) && Object.keys(states).length >= MAX_REMEMBERED_TOPICS) {
        logger?.warn?.(`[relay] Not remembering the locked state of ${topic}: ${MAX_REMEMBERED_TOPICS} relay channels are known already.`);
        return;
      }

      const previous = states[topic];
      states = { ...states, [topic]: state };
      if (previous !== undefined) {
        // Normally the contact mode never changes. When it flips, two callers disagree,
        // for example Laravel and a tablet that still has an old setting. Whichever
        // unlocked last decides where the reset leaves the turnstile.
        logger?.warn?.(
          `[relay] ${topic} was locked at ${previous} and this unlock says ${state}. Unlocks for this turnstile `
          + 'disagree about Contact mode: check Settings > Access, and that every tablet which opens this turnstile '
          + `uses the same setting. The safety reset uses ${state} for now.`,
        );
      } else {
        logger?.info?.(`[relay] ${topic} is locked at ${state}. The safety reset uses that from now on.`);
      }
      writeRelayStates(filePath, states, logger);
    },
  };
}

function readRelayStates(filePath, logger) {
  if (!filePath || !fs.existsSync(filePath)) {
    return {};
  }

  try {
    const saved = JSON.parse(fs.readFileSync(filePath, 'utf8'))?.resting_states ?? {};
    const states = {};
    for (const [topic, state] of Object.entries(saved)) {
      if (isRememberableTopic(topic) && (state === 'ON' || state === 'OFF')) {
        states[topic] = state;
      }
    }

    return states;
  } catch (error) {
    logger?.warn?.(`[relay] Could not read ${filePath}: ${messageOf(error)}`);
    return {};
  }
}

function writeRelayStates(filePath, states, logger) {
  if (!filePath) {
    return;
  }

  try {
    fs.mkdirSync(path.dirname(filePath), { recursive: true });
    const temp = `${filePath}.tmp`;
    fs.writeFileSync(temp, `${JSON.stringify({ resting_states: states }, null, 2)}\n`, 'utf8');
    fs.renameSync(temp, filePath);
  } catch (error) {
    // Still known while the service runs; a restart falls back to RELAY_CONTACT_MODE.
    logger?.warn?.(`[relay] Could not save ${filePath}: ${messageOf(error)}`);
  }
}

/**
 * Start the relay gateway: connect to MQTT, arm the safety reset, listen for unlocks.
 *
 * A missing broker is not fatal. The gateway logs a warning, keeps retrying in the
 * background and answers unlock requests with 502 until the broker connects. A port
 * that is already in use rejects, so the caller can stop the whole process.
 */
export async function startRelayGateway({ env = process.env, logger = console, stateFile = path.join(APP_ROOT, 'relay-state.json') } = {}) {
  const relayState = createRelayStateStore({ filePath: stateFile, logger });

  const passwordProblem = mqttPasswordProblem(env.MQTT_PASSWORD);
  if (passwordProblem !== null) {
    logger?.error?.(`[relay] ${passwordProblem}`);
  }

  const publisher = await createMqttPublisher(env, logger);

  // Runs on the first connection and on every reconnect, so a broker restart or a crash
  // in the middle of a pulse never leaves a relay channel in its unlock state.
  publisher.onConnect(() => {
    publishSafetyReset(publisher, env, logger, relayState).catch((error) => {
      logger?.error?.(`[relay] Safety reset failed: ${messageOf(error)}`);
    });
  });

  const connectTimeoutMs = envInt('MQTT_CONNECT_TIMEOUT_MS', DEFAULT_CONNECT_TIMEOUT_MS, env);
  const connected = await publisher.waitForConnection(connectTimeoutMs);
  if (!connected) {
    logger?.warn?.(`[relay] MQTT broker not reachable within ${connectTimeoutMs}ms. Starting anyway; unlock requests fail with 502 until it connects.`);
  }

  const token = envString('RELAY_GATEWAY_TOKEN', '', env);
  const allowNoAuth = envFlag('RELAY_GATEWAY_ALLOW_NO_AUTH', false, env);
  const tokenProblem = gatewayTokenProblem(token);
  if (allowNoAuth) {
    logger?.warn?.('[relay] RELAY_GATEWAY_ALLOW_NO_AUTH=true: unlock requests are accepted without a token. Development only.');
  } else if (tokenProblem !== null) {
    logger?.error?.(`[relay] ${tokenProblem} Until then every unlock request is refused.`);
  }

  const host = envString('RELAY_GATEWAY_HOST', DEFAULT_GATEWAY_HOST, env);
  const port = envInt('RELAY_GATEWAY_PORT', DEFAULT_GATEWAY_PORT, env);
  const server = createGatewayServer({ publisher, token, logger, relayState, allowNoAuth });

  try {
    await listenAsync(server, port, host);
  } catch (error) {
    publisher.end();
    throw error;
  }

  logger?.info?.(`[relay] Gateway listening on http://${host}:${port}`);

  return {
    name: 'relay gateway',
    server,
    publisher,
    async close() {
      await closeAsync(server);
      publisher.end();
    },
  };
}

function resolveCommandTopic(body) {
  if (typeof body?.topic === 'string' && body.topic.trim() !== '') {
    return assertPublishableTopic(normalizeTopic(body.topic));
  }

  const topicPrefix = normalizeTopicPrefix(body?.topic_prefix ?? process.env.RELAY_TOPIC_PREFIX ?? DEFAULT_TOPIC_PREFIX);
  const channel = normalizeChannel(body?.channel ?? process.env.RELAY_CHANNEL ?? DEFAULT_CHANNEL);

  return assertPublishableTopic(`${topicPrefix}/in/r${channel}`);
}

function normalizeSequence(sequence, contactMode) {
  if (!Array.isArray(sequence) || sequence.length !== 3) {
    return buildUnlockSequence(contactMode);
  }

  const normalized = sequence.map((message) => String(message).trim().toUpperCase());
  if (!normalized.every((message) => message === 'ON' || message === 'OFF')) {
    return buildUnlockSequence(contactMode);
  }

  return normalized;
}

function normalizeTopicPrefix(topicPrefix) {
  return `/${String(topicPrefix || DEFAULT_TOPIC_PREFIX).trim().replace(/^\/+|\/+$/g, '')}`;
}

function normalizeTopic(topic) {
  return `/${String(topic).trim().replace(/^\/+/, '')}`;
}

/** MQTT forbids publishing to a wildcard, and Mosquitto disconnects a client that tries. */
function isPublishableTopic(topic) {
  return typeof topic === 'string'
    && topic !== ''
    && !topic.includes('+')
    && !topic.includes('#')
    && !topic.includes('\u0000');
}

function assertPublishableTopic(topic) {
  if (!isPublishableTopic(topic)) {
    throw new Error('Relay topic cannot contain +, # or a NUL character.');
  }

  return topic;
}

function normalizeChannel(value) {
  const channel = Number.parseInt(String(value), 10);
  if (!Number.isInteger(channel) || channel < 1 || channel > 32) {
    throw new Error('Relay channel must be between 1 and 32.');
  }

  return channel;
}

function normalizePulseMs(value) {
  const pulseMs = Number.parseInt(String(value ?? DEFAULT_PULSE_MS), 10);
  if (!Number.isInteger(pulseMs) || pulseMs < 100 || pulseMs > 10000) {
    throw new Error('Relay pulse must be between 100ms and 10000ms.');
  }

  return pulseMs;
}

function normalizeQos(value) {
  const qos = Number.parseInt(String(value ?? process.env.MQTT_QOS ?? 0), 10);
  return [0, 1, 2].includes(qos) ? qos : 0;
}

function isAuthorized(request, token) {
  if (!token) {
    return false;
  }

  const authorization = request.headers.authorization ?? '';
  const headerToken = request.headers['x-relay-gateway-token'] ?? '';

  return safeEquals(authorization, `Bearer ${token}`) || safeEquals(headerToken, token);
}

function safeEquals(a, b) {
  const aBuffer = Buffer.from(String(a));
  const bBuffer = Buffer.from(String(b));

  return aBuffer.length === bBuffer.length && crypto.timingSafeEqual(aBuffer, bBuffer);
}

function messageOf(error) {
  return error instanceof Error ? error.message : String(error);
}

function delay(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}
