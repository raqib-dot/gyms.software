#!/usr/bin/env node
/**
 * Gyms Software kiosk service.
 *
 * One process for what sits next to a gym's kiosk:
 *   - fingerprint: URU 4500 capture over WebSocket (8765) and the matching engine over HTTP (8766)
 *   - relay: HTTP unlock endpoint (8787) that pulses the turnstile relay board over MQTT
 *   - database sync: keeps this PC's local database and the gym's server in step, so the
 *     kiosks carry on when the internet is down (status on 8788)
 *
 * Fingerprint and relay start unless FINGERPRINT_SERVICE_ENABLED / RELAY_GATEWAY_ENABLED are
 * false. Database sync only starts when DATABASE_SYNC_ENABLED is true, because it needs the
 * Gyms Software app and a database installed on this PC first.
 */
import path from 'node:path';

import { APP_ROOT, envFlag, envInt, envString, loadEnvironment } from './env.mjs';
import { startFingerprintService } from './fingerprint/index.mjs';
import { FINGERPRINT_LOG_NAME } from './fingerprint/service-logs.mjs';
import { createFileLogger } from './logger.mjs';
import { startRelayGateway } from './relay/gateway.mjs';
import { startDatabaseSync } from './sync/index.mjs';

const APP_LOG_NAME = 'kiosk-service';
const SHUTDOWN_GRACE_MS = 5000;

async function main() {
  const env = process.env;

  const dotenvKeys = loadEnvironment({ env, logger: console }).flatMap((file) => file.keys);

  // KIOSK_SERVICE_* are the current names; FINGERPRINT_LOG_* still work for existing installs.
  const logDir = path.resolve(envString('KIOSK_SERVICE_LOG_DIR', envString('FINGERPRINT_LOG_DIR', path.join(APP_ROOT, 'logs'), env), env));
  const retentionDays = envInt('KIOSK_SERVICE_LOG_RETENTION_DAYS', envInt('FINGERPRINT_LOG_RETENTION_DAYS', 30, env), env);

  const appLogger = createFileLogger({ name: APP_LOG_NAME, dir: logDir, retentionDays });
  const fingerprintLogger = createFileLogger({ name: FINGERPRINT_LOG_NAME, dir: logDir, retentionDays });

  const fingerprintEnabled = envFlag('FINGERPRINT_SERVICE_ENABLED', true, env);
  const relayEnabled = envFlag('RELAY_GATEWAY_ENABLED', true, env);
  const syncEnabled = envFlag('DATABASE_SYNC_ENABLED', false, env);

  if (!fingerprintEnabled && !relayEnabled && !syncEnabled) {
    appLogger.error('Nothing to run: FINGERPRINT_SERVICE_ENABLED, RELAY_GATEWAY_ENABLED and DATABASE_SYNC_ENABLED are all false.');
    process.exit(1);
  }

  appLogger.info(`Gyms Software kiosk service starting (pid ${process.pid}, node ${process.version})`);
  appLogger.info(`Log directory: ${logDir}`);

  const components = [];

  try {
    if (fingerprintEnabled) {
      components.push(await startFingerprintService({ env, logger: fingerprintLogger, logDir }));
    } else {
      appLogger.info('Fingerprint service disabled (FINGERPRINT_SERVICE_ENABLED=false)');
    }

    if (relayEnabled) {
      components.push(await startRelayGateway({ env, logger: appLogger }));
    } else {
      appLogger.info('Relay gateway disabled (RELAY_GATEWAY_ENABLED=false)');
    }

  } catch (error) {
    appLogger.error(`Startup failed: ${error instanceof Error ? error.message : String(error)}`);
    if (error?.code === 'EADDRINUSE') {
      appLogger.error(`Port ${error.address}:${error.port} is already in use. Stop the other process or change the port in .env.`);
    }
    await Promise.allSettled(components.map((component) => component.close()));
    process.exit(1);
  }

  // Sync starts last, and on its own terms.
  //
  // It is the one component a gym can lose for an hour without anybody noticing:
  // the queue keeps and goes up later. The fingerprint reader and the turnstile are
  // what people are standing in front of. So a port clash or a half-finished install
  // here must not take those two down, which is exactly what sharing the catch above
  // would do.
  if (syncEnabled) {
    try {
      components.push(await startDatabaseSync({ env, logger: appLogger, dotenvKeys }));
    } catch (error) {
      appLogger.error(`Database sync did not start: ${error instanceof Error ? error.message : String(error)}`);
      if (error?.code === 'EADDRINUSE') {
        appLogger.error(`Port ${error.address}:${error.port} is already in use. Change DATABASE_SYNC_STATUS_PORT in .env.`);
      }
      appLogger.error('Carrying on without it. This PC will not send or fetch anything until that is fixed and the service is restarted.');
    }
  } else {
    appLogger.info('Database sync disabled (DATABASE_SYNC_ENABLED is not true)');
  }

  appLogger.info(`Ready: ${components.map((component) => component.name).join(' + ')}`);

  let shuttingDown = false;
  const shutdown = async (signal) => {
    if (shuttingDown) {
      return;
    }
    shuttingDown = true;

    appLogger.info(`${signal} received, shutting down`);
    setTimeout(() => process.exit(0), SHUTDOWN_GRACE_MS).unref();

    await Promise.allSettled(components.map((component) => component.close()));
    appLogger.info('Stopped');
    process.exit(0);
  };

  process.on('SIGINT', () => shutdown('SIGINT'));
  process.on('SIGTERM', () => shutdown('SIGTERM'));
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
