import path from 'node:path';

import { APP_ROOT, envFlag, envFloat, envInt, envString } from '../env.mjs';
import { closeAsync, listenAsync } from '../http.mjs';
import { createEngineServer } from './engine.mjs';
import { createEnrollmentStore } from './enrollments.mjs';
import { createMatcher } from './matching.mjs';
import { createScanner } from './scanner.mjs';
import { FINGERPRINT_LOG_NAME, createServiceLogReader } from './service-logs.mjs';
import { createOriginGate, parseAllowedOrigins, startCaptureBridge } from './websocket.mjs';

const DEFAULT_HOST = '127.0.0.1';
const DEFAULT_WS_PORT = 8765;
const DEFAULT_ENGINE_PORT = 8766;
const DEFAULT_MATCH_THRESHOLD = 0.92;
const DEFAULT_MATCH_MARGIN = 0.08;
const DEFAULT_LOG_TAIL_BYTES = 512 * 1024;

/**
 * Start the fingerprint component: the browser WebSocket bridge and the HTTP engine.
 *
 * Throws before binding anything when FINGERPRINT_ENGINE_API_KEY is missing (unless
 * FINGERPRINT_ENGINE_ALLOW_NO_AUTH=true), and rejects when a port is already in use.
 */
export async function startFingerprintService({ env = process.env, logger = console, logDir }) {
  const apiKey = envString('FINGERPRINT_ENGINE_API_KEY', '', env);
  const allowNoAuth = envFlag('FINGERPRINT_ENGINE_ALLOW_NO_AUTH', false, env);

  if (!allowNoAuth && !apiKey) {
    throw new Error(
      'FINGERPRINT_ENGINE_API_KEY is required for the fingerprint engine HTTP API. '
      + 'Set it (recommended), set FINGERPRINT_ENGINE_ALLOW_NO_AUTH=true for local development only, '
      + 'or set FINGERPRINT_SERVICE_ENABLED=false on a PC without a scanner.',
    );
  }

  const host = envString('FINGERPRINT_SERVICE_HOST', DEFAULT_HOST, env);
  const wsPort = envInt('FINGERPRINT_SERVICE_PORT', DEFAULT_WS_PORT, env);
  const enginePort = envInt('FINGERPRINT_ENGINE_PORT', DEFAULT_ENGINE_PORT, env);

  // Laravel's BIOMETRIC_* values win when this service shares a .env with Laravel.
  const defaultThreshold = envFloat('BIOMETRIC_MATCH_THRESHOLD', envFloat('FINGERPRINT_ENGINE_MATCH_THRESHOLD', DEFAULT_MATCH_THRESHOLD, env), env);
  const defaultMargin = envFloat('BIOMETRIC_MATCH_MARGIN', envFloat('FINGERPRINT_ENGINE_MATCH_MARGIN', DEFAULT_MATCH_MARGIN, env), env);

  const enrollmentsPath = envString('FINGERPRINT_ENGINE_DB_PATH', null, env);

  const scanner = createScanner({ env, logger });
  const matcher = createMatcher({ verifyFmd: (enrolled, probe) => scanner.verifyFmd(enrolled, probe), logger });
  const enrollments = createEnrollmentStore({
    filePath: enrollmentsPath ? path.resolve(enrollmentsPath) : path.join(APP_ROOT, 'enrollments.json'),
    logger,
  });
  const serviceLogs = createServiceLogReader({
    dir: logDir,
    name: FINGERPRINT_LOG_NAME,
    tailBytes: envInt('FINGERPRINT_LOG_TAIL_BYTES', DEFAULT_LOG_TAIL_BYTES, env),
  });

  const originGate = createOriginGate({
    allowedOrigins: parseAllowedOrigins(envString('FINGERPRINT_ALLOWED_ORIGINS', '', env)),
    pinFile: path.join(APP_ROOT, 'fingerprint-origin.json'),
    // Laravel signs the tickets on the reader address it gives its pages with this key.
    ticketKey: apiKey,
    logger,
  });

  const bridge = await startCaptureBridge({ host, port: wsPort, scanner, logger, originGate });

  const engine = createEngineServer({
    apiKey,
    allowNoAuth,
    scanner,
    matcher,
    enrollments,
    serviceLogs,
    defaultThreshold,
    defaultMargin,
    logger,
  });

  try {
    await listenAsync(engine, enginePort, host);
  } catch (error) {
    await bridge.close();
    throw error;
  }

  logger.log(`Fingerprint service started on ws://${host}:${wsPort}`);
  logger.log(`Fingerprint reader ${originGate.describe()}`);
  logger.log(`✓ Fingerprint engine listening on http://${host}:${enginePort}`);
  if (allowNoAuth) {
    logger.warn('⚠️  FINGERPRINT_ENGINE_ALLOW_NO_AUTH=true: the engine API accepts requests without an API key.');
  }
  logger.log('Waiting for URU 4500 scanner connections...\n');

  scanner.initialize();

  return {
    name: 'fingerprint service',
    scanner,
    async close() {
      await bridge.close();
      await closeAsync(engine);
    },
  };
}
