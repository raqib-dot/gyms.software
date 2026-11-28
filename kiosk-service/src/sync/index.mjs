/**
 * Database sync: keeps the gym PC's local database and the gym's server in step.
 *
 * The PC runs the same Laravel app as the server against its own MySQL/MariaDB, and the
 * kiosks use that copy while the internet is down (docs/KIOSK_OFFLINE_MODE.md). All of the
 * sync rules live in that app, in `php artisan offline:sync`. This component is what runs
 * it: sending every 30 seconds, fetching every minute, one run at a time, for as long as
 * the kiosk service is up. Nothing else on the PC has to be scheduled.
 *
 * While the server cannot be reached, a cheap check (GET <server>/up, no PHP) asks every
 * few seconds whether it is back, and the moment it answers a full sync runs both ways:
 * what happened here goes up and the server's changes come down straight away, not up to
 * half a minute later. PHP itself keeps its usual pace, because starting it costs seconds.
 *
 * A server that cannot be reached is the normal case this exists for, so it is reported
 * on /status and logged once, not treated as a fault.
 */
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';

import { envInt, envString } from '../env.mjs';
import { closeAsync, listenAsync, sendJson } from '../http.mjs';
import { parseSyncSummary, runArtisan } from './artisan.mjs';

const DEFAULT_PHP_PATH = 'php';
const DEFAULT_PUSH_SECONDS = 30;
const DEFAULT_PULL_SECONDS = 60;
const DEFAULT_RUN_TIMEOUT_SECONDS = 900;
const DEFAULT_STATUS_HOST = '127.0.0.1';
const DEFAULT_STATUS_PORT = 8788;
const DEFAULT_RECONNECT_SECONDS = 5;
const MIN_INTERVAL_SECONDS = 5;
const MIN_RECONNECT_SECONDS = 2;
// After an outage the queue goes up a batch at a time. While batches are landing, the
// next one follows straight away instead of waiting out the interval.
const BACKLOG_DELAY_MS = 2000;
const REPEAT_PROBLEM_LOG_MS = 600_000;

export function readSyncConfig(env = process.env) {
  const appDir = envString('DATABASE_SYNC_APP_DIR', '', env);

  return {
    appDir: appDir === '' ? '' : path.resolve(appDir),
    phpPath: envString('DATABASE_SYNC_PHP_PATH', DEFAULT_PHP_PATH, env),
    pushMs: Math.max(MIN_INTERVAL_SECONDS, envInt('DATABASE_SYNC_PUSH_SECONDS', DEFAULT_PUSH_SECONDS, env)) * 1000,
    pullMs: Math.max(MIN_INTERVAL_SECONDS, envInt('DATABASE_SYNC_PULL_SECONDS', DEFAULT_PULL_SECONDS, env)) * 1000,
    reconnectMs: Math.max(MIN_RECONNECT_SECONDS, envInt('DATABASE_SYNC_RECONNECT_SECONDS', DEFAULT_RECONNECT_SECONDS, env)) * 1000,
    runTimeoutMs: Math.max(30, envInt('DATABASE_SYNC_RUN_TIMEOUT_SECONDS', DEFAULT_RUN_TIMEOUT_SECONDS, env)) * 1000,
    statusHost: envString('DATABASE_SYNC_STATUS_HOST', DEFAULT_STATUS_HOST, env),
    statusPort: envInt('DATABASE_SYNC_STATUS_PORT', DEFAULT_STATUS_PORT, env),
  };
}

/**
 * Run `offline:sync` once and turn whatever happened into one plain outcome.
 *
 * @returns {Promise<{ok: boolean, problem: string|null, summary: object|null}>}
 */
export async function runSyncOnce(direction, { config, env = process.env, execute = runArtisan, exists = fs.existsSync } = {}) {
  if (config.appDir === '') {
    return failed('DATABASE_SYNC_APP_DIR is not set, so there is no app to sync.');
  }

  if (!exists(path.join(config.appDir, 'artisan'))) {
    return failed(`No Gyms Software app found in ${config.appDir}.`);
  }

  const args = ['offline:sync', '--json'];
  if (direction === 'push' || direction === 'pull') {
    args.push(`--${direction}`);
  }

  const result = await execute({
    phpPath: config.phpPath,
    appDir: config.appDir,
    args,
    timeoutMs: config.runTimeoutMs,
    env,
  });

  if (result.spawnError) {
    return failed(`PHP could not be started (${config.phpPath}): ${result.spawnError}`);
  }

  if (result.timedOut) {
    return failed(`The sync was stopped after ${Math.round(config.runTimeoutMs / 1000)} seconds without finishing.`);
  }

  const summary = parseSyncSummary(result.stdout);
  if (summary === null) {
    const detail = firstLine(result.stderr) || firstLine(result.stdout) || `exit code ${result.code}`;
    return failed(`The app did not report a result: ${detail}`);
  }

  if (summary.skipped === 'not_a_hub') {
    return failed('The app on this PC is not set up as the gym PC. Set OFFLINE_ROLE=hub in its .env.', summary);
  }

  if (summary.skipped === 'not_activated') {
    return failed('This PC has not been connected to a gym yet. Run: php artisan offline:activate', summary);
  }

  if (summary.cloud_reachable === false) {
    return failed(null, summary);
  }

  return { ok: summary.ok === true, problem: summary.ok === true ? null : firstProblemIn(summary), summary };
}

/**
 * The timing loop. One run at a time; sending and fetching each on their own interval,
 * measured from the end of the last run so a slow run never stacks up behind itself.
 */
export function createSyncLoop({
  config,
  run,
  probe = null,
  logger = console,
  now = Date.now,
  setTimer = setTimeout,
  clearTimer = clearTimeout,
}) {
  const state = {
    running: false,
    cloud_reachable: null,
    pending: null,
    stuck: null,
    problem: null,
    consecutive_failures: 0,
    last_run_at: null,
    last_ok_at: null,
    last_push: null,
    last_pull: null,
  };

  let nextPushAt = 0;
  let nextPullAt = 0;
  let timer = null;
  let inFlight = null;
  let stopped = false;
  let rerunRequested = false;
  let lastLoggedKey = null;
  let lastLoggedAt = 0;
  let probeTimer = null;
  let probing = false;

  // Cut off from the server: ask it, cheaply, every few seconds whether it is back, and
  // sync both ways the moment it is. Stops once a run reaches the server again.
  const watchForReconnect = (cutOff) => {
    if (!cutOff || probe === null || stopped) {
      if (probeTimer !== null) {
        clearTimer(probeTimer);
        probeTimer = null;
      }
      return;
    }
    if (probeTimer !== null) {
      return;
    }

    const check = () => {
      probeTimer = null;
      if (stopped) {
        return;
      }
      if (probing || inFlight !== null) {
        probeTimer = setTimer(check, config.reconnectMs);
        return;
      }

      probing = true;
      Promise.resolve()
        .then(() => probe())
        .catch(() => false)
        .then((back) => {
          probing = false;
          if (stopped) {
            return;
          }
          if (back === true) {
            logger?.info?.("[sync] The gym's server answers again; syncing now.");
            loopApi.syncNow();
            return;
          }
          probeTimer = setTimer(check, config.reconnectMs);
        });
    };

    probeTimer = setTimer(check, config.reconnectMs);
  };

  const schedule = () => {
    if (stopped || timer !== null || inFlight !== null) {
      return;
    }

    timer = setTimer(tick, Math.max(0, Math.min(nextPushAt, nextPullAt) - now()));
  };

  const tick = () => {
    timer = null;
    if (stopped) {
      return;
    }

    const at = now();
    const push = at >= nextPushAt;
    const pull = at >= nextPullAt;
    const direction = push && pull ? 'both' : push ? 'push' : 'pull';

    state.running = true;
    inFlight = Promise.resolve()
      .then(() => run(direction))
      .catch((error) => failed(`The sync could not run: ${error instanceof Error ? error.message : String(error)}`))
      .then((outcome) => {
        record(direction, outcome);
      })
      .catch((error) => {
        logger?.error?.(`[sync] ${error instanceof Error ? error.message : String(error)}`);
      })
      .finally(() => {
        state.running = false;
        inFlight = null;

        // Asked for while this run was going. The run has just set both times into the
        // future, so put them back or the request would be quietly dropped.
        if (rerunRequested) {
          rerunRequested = false;
          nextPushAt = 0;
          nextPullAt = 0;
        }

        schedule();
      });
  };

  const record = (direction, outcome) => {
    const at = now();
    const stamp = new Date(at).toISOString();
    const summary = outcome.summary ?? null;

    state.last_run_at = stamp;
    state.problem = outcome.problem;

    if (summary !== null) {
      state.cloud_reachable = typeof summary.cloud_reachable === 'boolean' ? summary.cloud_reachable : state.cloud_reachable;
      state.pending = Number.isInteger(summary.pending) ? summary.pending : state.pending;
      state.stuck = Number.isInteger(summary.stuck) ? summary.stuck : state.stuck;

      if (summary.push) {
        state.last_push = { at: stamp, ...summary.push };
      }
      if (summary.pull) {
        state.last_pull = { at: stamp, ...summary.pull };
      }
    }

    if (outcome.ok) {
      state.consecutive_failures = 0;
      state.last_ok_at = stamp;
    } else {
      state.consecutive_failures += 1;
    }

    if (direction !== 'pull') {
      nextPushAt = at + (hasBacklogMoving(summary) ? BACKLOG_DELAY_MS : config.pushMs);
    }
    if (direction !== 'push') {
      nextPullAt = at + config.pullMs;
    }

    watchForReconnect(outcome.ok !== true && outcome.problem === null);

    report(outcome, at);
  };

  // Say it when it changes, and again every ten minutes while it is still wrong. A PC
  // with no line would otherwise write the same sentence to the log 2,880 times a day.
  const report = (outcome, at) => {
    const summary = outcome.summary ?? null;
    const moved = describeTransfer(summary);
    if (moved !== null) {
      logger?.info?.(`[sync] ${moved}`);
    }

    const key = outcome.ok
      ? 'ok'
      : outcome.problem ?? 'unreachable';

    if (key === lastLoggedKey && (outcome.ok || at - lastLoggedAt < REPEAT_PROBLEM_LOG_MS)) {
      return;
    }

    const held = Number.isInteger(state.pending) && state.pending > 0 ? ` ${state.pending} waiting to go up.` : '';

    if (outcome.ok) {
      logger?.info?.(`[sync] In step with the gym's server.${held}`);
    } else if (outcome.problem === null) {
      logger?.warn?.(`[sync] The gym's server cannot be reached. Kiosks carry on from this PC.${held}`);
    } else {
      logger?.error?.(`[sync] ${outcome.problem}`);
    }

    lastLoggedKey = key;
    lastLoggedAt = at;
  };

  const loopApi = {
    state,
    start() {
      schedule();
    },
    /** Run both directions as soon as possible. Folds into the run in progress if there is one. */
    syncNow() {
      nextPushAt = 0;
      nextPullAt = 0;

      if (inFlight !== null) {
        rerunRequested = true;
        return;
      }

      if (timer !== null) {
        clearTimer(timer);
        timer = null;
      }

      schedule();
    },
    async close() {
      stopped = true;

      if (timer !== null) {
        clearTimer(timer);
        timer = null;
      }
      if (probeTimer !== null) {
        clearTimer(probeTimer);
        probeTimer = null;
      }

      await inFlight;
    },
  };

  return loopApi;
}

/**
 * Whether the gym's server answers at all: GET <server>/up, a few seconds at most, no PHP.
 * The address is DATABASE_SYNC_CLOUD_URL, else OFFLINE_CLOUD_URL in the app's .env (read
 * each time, so a PC activated after the service started is picked up). Resolves false
 * when there is no address yet.
 */
export function createCloudProbe({ config, env = process.env, fetchImpl = globalThis.fetch, readFile = fs.readFileSync, timeoutMs = 4000 }) {
  return async () => {
    const base = cloudUrlFor(config, env, readFile);
    if (base === '' || typeof fetchImpl !== 'function') {
      return false;
    }

    try {
      const response = await fetchImpl(`${base}/up`, { method: 'GET', signal: AbortSignal.timeout(timeoutMs) });
      // A proxy answering 502/503/504 for a server it cannot reach is not the server.
      return response.status < 500;
    } catch {
      return false;
    }
  };
}

function cloudUrlFor(config, env, readFile) {
  const configured = envString('DATABASE_SYNC_CLOUD_URL', '', env);
  if (configured !== '') {
    return configured.replace(/\/+$/, '');
  }
  if (config.appDir === '') {
    return '';
  }

  try {
    const text = String(readFile(path.join(config.appDir, '.env'), 'utf8'));
    const match = text.match(/^\s*OFFLINE_CLOUD_URL\s*=\s*["']?([^"'\r\n#]+)["']?\s*$/m);
    return match ? match[1].trim().replace(/\/+$/, '') : '';
  } catch {
    return '';
  }
}

export function createStatusServer({ loop, logger = console }) {
  return http.createServer((request, response) => {
    const { state } = loop;

    if (request.method === 'GET' && request.url === '/health') {
      sendJson(response, 200, {
        success: true,
        status: 'ok',
        cloud_reachable: state.cloud_reachable,
        pending: state.pending,
        stuck: state.stuck,
        problem: state.problem,
      });
      return;
    }

    if (request.method === 'GET' && request.url === '/status') {
      sendJson(response, 200, { success: true, ...state });
      return;
    }

    if (request.method === 'POST' && request.url === '/sync') {
      // Only from this PC. It is harmless from anywhere — runs never overlap — but there
      // is no reason for a tablet to be able to make the PC do work.
      if (!isLoopback(request.socket.remoteAddress)) {
        sendJson(response, 403, { success: false, message: 'Only available on this PC.' });
        return;
      }

      logger?.info?.('[sync] Sync requested now');
      loop.syncNow();
      sendJson(response, 202, { success: true, accepted: true });
      return;
    }

    sendJson(response, 404, { success: false, message: 'Not found.' });
  });
}

/**
 * Start the database sync: the loop, and a small status API for the tray and installer.
 *
 * A missing app folder or PHP is not fatal. It is reported on /status and retried, so
 * the fingerprint reader and turnstile keep working on a PC where this part is not
 * finished being set up. A port that is already in use rejects, like the other components.
 *
 * `dotenvKeys` are the names this service read from its own .env files. They are kept
 * out of the PHP process, because Laravel lets a real environment variable win over its
 * .env — and a value read here at startup would hide one `offline:activate` wrote since.
 */
export async function startDatabaseSync({ env = process.env, logger = console, dotenvKeys = [] } = {}) {
  const config = readSyncConfig(env);

  const childEnv = { ...env };
  for (const key of dotenvKeys) {
    delete childEnv[key];
  }

  const loop = createSyncLoop({
    config,
    logger,
    run: (direction) => runSyncOnce(direction, { config, env: childEnv }),
    probe: createCloudProbe({ config, env }),
  });

  logger?.info?.(`[sync] App folder: ${config.appDir || '(not set)'}`);
  logger?.info?.(`[sync] Sending every ${config.pushMs / 1000}s, fetching every ${config.pullMs / 1000}s`);

  // The status API is how the tray and the installer ask how things are going. The
  // syncing itself is what the gym is actually owed, so losing the port costs the
  // answer, not the work.
  let server = createStatusServer({ loop, logger });

  try {
    await listenAsync(server, config.statusPort, config.statusHost);
    logger?.info?.(`[sync] Status on http://${config.statusHost}:${config.statusPort}/status`);
  } catch (error) {
    server = null;
    logger?.error?.(`[sync] Status page unavailable on ${config.statusHost}:${config.statusPort}: ${error instanceof Error ? error.message : String(error)}`);
    logger?.error?.('[sync] Sending and fetching carry on. Use `php artisan offline:status` on this PC to see how it is doing.');
  }

  loop.start();

  return {
    name: 'database sync',
    server,
    loop,
    async close() {
      await Promise.all([server === null ? Promise.resolve() : closeAsync(server), loop.close()]);
    },
  };
}

function failed(problem, summary = null) {
  return { ok: false, problem, summary };
}

function hasBacklogMoving(summary) {
  if (summary === null || summary.cloud_reachable !== true || !summary.push) {
    return false;
  }

  const landed = (summary.push.applied ?? 0) + (summary.push.duplicate ?? 0);
  return landed > 0 && Number.isInteger(summary.pending) && summary.pending > 0;
}

function describeTransfer(summary) {
  if (summary === null) {
    return null;
  }

  const parts = [];
  const sent = summary.push?.sent ?? 0;
  if (sent > 0) {
    const refused = summary.push.conflict ?? 0;
    const retry = summary.push.error ?? 0;
    parts.push(`sent ${sent}${refused > 0 ? `, ${refused} refused` : ''}${retry > 0 ? `, ${retry} to try again` : ''}`);
  }

  const rows = summary.pull?.rows ?? 0;
  if (rows > 0) {
    parts.push(`fetched ${rows} change${rows === 1 ? '' : 's'}`);
  }

  return parts.length > 0 ? `${parts.join('; ')}.` : null;
}

function firstProblemIn(summary) {
  // The line is fine and the server said no. Waiting will not fix this one, so it must
  // not be reported as the server being out of reach.
  if (Number.isInteger(summary.cloud_status) && (summary.cloud_status < 200 || summary.cloud_status >= 300)) {
    return `The gym's server answered but did not accept this PC (HTTP ${summary.cloud_status}).`;
  }

  if (typeof summary.push?.failed === 'string' && summary.push.failed !== '') {
    return `Could not send: ${summary.push.failed}`;
  }

  if (typeof summary.pull?.failed === 'string' && summary.pull.failed !== '') {
    return `Could not fetch: ${summary.pull.failed}`;
  }

  const [table, error] = Object.entries(summary.pull?.errors ?? {})[0] ?? [];
  return table ? `Could not fetch ${table}: ${error}` : 'The sync reported a problem without saying what it was.';
}

function firstLine(text) {
  return String(text ?? '').split(/\r?\n/).map((line) => line.trim()).find((line) => line !== '') ?? '';
}

function isLoopback(address) {
  return address === '127.0.0.1' || address === '::1' || address === '::ffff:127.0.0.1';
}
