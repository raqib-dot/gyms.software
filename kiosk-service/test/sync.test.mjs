import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { listenAsync } from '../src/http.mjs';
import { parseSyncSummary, runArtisan } from '../src/sync/artisan.mjs';
import { createCloudProbe, createStatusServer, createSyncLoop, readSyncConfig, runSyncOnce } from '../src/sync/index.mjs';

const silent = { info() {}, warn() {}, error() {} };

const CONFIG = {
  appDir: path.resolve('/gym-app'),
  phpPath: 'php',
  pushMs: 30_000,
  pullMs: 60_000,
  reconnectMs: 5_000,
  runTimeoutMs: 900_000,
};

function summary(overrides = {}) {
  return {
    offline_sync: 1,
    ok: true,
    skipped: null,
    cloud_reachable: true,
    push: { sent: 0, applied: 0, duplicate: 0, conflict: 0, error: 0, failed: null },
    pull: { rows: 0, errors: {}, failed: null },
    pending: 0,
    stuck: 0,
    ...overrides,
  };
}

/** Timers that only move when the test says so. */
function fakeClock() {
  let time = 1_000_000;
  const timers = [];
  const settle = () => new Promise((resolve) => setImmediate(resolve));

  return {
    now: () => time,
    setTimer(fn, ms) {
      const handle = { fn, at: time + ms };
      timers.push(handle);
      return handle;
    },
    clearTimer(handle) {
      const index = timers.indexOf(handle);
      if (index >= 0) {
        timers.splice(index, 1);
      }
    },
    async advance(ms) {
      const target = time + ms;

      // Let a run that has just been finished set its next timer before looking for it.
      await settle();

      for (;;) {
        const due = timers.filter((timer) => timer.at <= target).sort((a, b) => a.at - b.at)[0];
        if (!due) {
          break;
        }

        timers.splice(timers.indexOf(due), 1);
        time = Math.max(time, due.at);
        due.fn();
        await settle();
      }

      time = target;
      await settle();
    },
  };
}

function recordingLogger() {
  const lines = [];
  return {
    lines,
    info: (line) => lines.push(['info', line]),
    warn: (line) => lines.push(['warn', line]),
    error: (line) => lines.push(['error', line]),
  };
}

// ---------------------------------------------------------------------------
// Config
// ---------------------------------------------------------------------------

test('sync config has working defaults and refuses intervals that would hammer the PC', () => {
  const defaults = readSyncConfig({});
  assert.equal(defaults.appDir, '');
  assert.equal(defaults.phpPath, 'php');
  assert.equal(defaults.pushMs, 30_000);
  assert.equal(defaults.pullMs, 60_000);
  assert.equal(defaults.reconnectMs, 5_000);
  assert.equal(defaults.statusHost, '127.0.0.1');
  assert.equal(defaults.statusPort, 8788);

  const tight = readSyncConfig({ DATABASE_SYNC_PUSH_SECONDS: '1', DATABASE_SYNC_PULL_SECONDS: '0', DATABASE_SYNC_RECONNECT_SECONDS: '0' });
  assert.equal(tight.pushMs, 5_000);
  assert.equal(tight.pullMs, 5_000);
  assert.equal(tight.reconnectMs, 2_000);
});

// ---------------------------------------------------------------------------
// Reading what the app said
// ---------------------------------------------------------------------------

test('parseSyncSummary reads the last summary line and ignores everything else PHP printed', () => {
  const stdout = [
    'PHP Deprecated: something in vendor',
    '{"not":"ours"}',
    JSON.stringify(summary({ pending: 1 })),
    JSON.stringify(summary({ pending: 4 })),
    '',
  ].join('\r\n');

  assert.equal(parseSyncSummary(stdout).pending, 4);
  assert.equal(parseSyncSummary('Could not open input file: artisan'), null);
  assert.equal(parseSyncSummary(''), null);
});

// ---------------------------------------------------------------------------
// One run
// ---------------------------------------------------------------------------

test('runSyncOnce names what is missing before it tries to start PHP', async () => {
  let executed = 0;
  const execute = async () => {
    executed += 1;
    return { code: 0, stdout: '', stderr: '' };
  };

  const unset = await runSyncOnce('both', { config: { ...CONFIG, appDir: '' }, execute, exists: () => true });
  assert.equal(unset.ok, false);
  assert.match(unset.problem, /DATABASE_SYNC_APP_DIR is not set/);

  const missing = await runSyncOnce('both', { config: CONFIG, execute, exists: () => false });
  assert.equal(missing.ok, false);
  assert.match(missing.problem, /No Gyms Software app found in/);

  assert.equal(executed, 0);
});

test('runSyncOnce asks for one direction only when told to', async () => {
  const seen = [];
  const execute = async ({ args }) => {
    seen.push(args);
    return { code: 0, stdout: JSON.stringify(summary()), stderr: '' };
  };

  for (const direction of ['both', 'push', 'pull']) {
    await runSyncOnce(direction, { config: CONFIG, execute, exists: () => true });
  }

  assert.deepEqual(seen, [
    ['offline:sync', '--json'],
    ['offline:sync', '--json', '--push'],
    ['offline:sync', '--json', '--pull'],
  ]);
});

test('runSyncOnce turns each way a run can go into one plain outcome', async () => {
  const outcomeOf = (result) => runSyncOnce('both', { config: CONFIG, execute: async () => result, exists: () => true });

  const noPhp = await outcomeOf({ code: null, spawnError: 'spawn php ENOENT', stdout: '', stderr: '' });
  assert.match(noPhp.problem, /PHP could not be started \(php\): spawn php ENOENT/);

  const hung = await outcomeOf({ code: null, timedOut: true, stdout: '', stderr: '' });
  assert.match(hung.problem, /stopped after 900 seconds/);

  const crashed = await outcomeOf({ code: 255, stdout: '', stderr: '\nPHP Fatal error: boom\nstack' });
  assert.equal(crashed.problem, 'The app did not report a result: PHP Fatal error: boom');

  const notHub = await outcomeOf({ code: 0, stdout: JSON.stringify(summary({ skipped: 'not_a_hub' })), stderr: '' });
  assert.match(notHub.problem, /OFFLINE_ROLE=hub/);

  const notActivated = await outcomeOf({ code: 1, stdout: JSON.stringify(summary({ ok: false, skipped: 'not_activated' })), stderr: '' });
  assert.match(notActivated.problem, /offline:activate/);

  // No line to the server is what this whole feature is for. It is not a fault, so
  // there is no problem text — only the fact.
  const noLine = await outcomeOf({ code: 1, stdout: JSON.stringify(summary({ ok: false, cloud_reachable: false, pending: 7 })), stderr: '' });
  assert.equal(noLine.ok, false);
  assert.equal(noLine.problem, null);
  assert.equal(noLine.summary.pending, 7);

  // Answered, but with a no. Not the same news as a dead line, and waiting will not fix it.
  const refused = await outcomeOf({ code: 1, stdout: JSON.stringify(summary({ ok: false, cloud_status: 401 })), stderr: '' });
  assert.equal(refused.problem, "The gym's server answered but did not accept this PC (HTTP 401).");

  const badTable = await outcomeOf({
    code: 1,
    stdout: JSON.stringify(summary({ ok: false, pull: { rows: 0, errors: { users: 'HTTP 500' }, failed: null } })),
    stderr: '',
  });
  assert.equal(badTable.problem, 'Could not fetch users: HTTP 500');

  const fine = await outcomeOf({ code: 0, stdout: JSON.stringify(summary()), stderr: '' });
  assert.deepEqual([fine.ok, fine.problem], [true, null]);
});

// ---------------------------------------------------------------------------
// The loop
// ---------------------------------------------------------------------------

test('the loop syncs both ways at once on start, then sends twice as often as it fetches', async () => {
  const clock = fakeClock();
  const directions = [];
  const loop = createSyncLoop({
    config: CONFIG,
    logger: silent,
    run: async (direction) => {
      directions.push(direction);
      return { ok: true, problem: null, summary: summary() };
    },
    ...clock,
  });

  loop.start();
  await clock.advance(0);
  await clock.advance(30_000);
  await clock.advance(30_000);
  await clock.advance(30_000);

  assert.deepEqual(directions, ['both', 'push', 'both', 'push']);
  assert.equal(loop.state.cloud_reachable, true);
  assert.equal(loop.state.consecutive_failures, 0);

  await loop.close();
});

test('the loop never starts a second run while one is still going', async () => {
  const clock = fakeClock();
  let running = 0;
  let mostAtOnce = 0;
  let finish;

  const loop = createSyncLoop({
    config: CONFIG,
    logger: silent,
    run: () => new Promise((resolve) => {
      running += 1;
      mostAtOnce = Math.max(mostAtOnce, running);
      finish = () => {
        running -= 1;
        resolve({ ok: true, problem: null, summary: summary() });
      };
    }),
    ...clock,
  });

  loop.start();
  await clock.advance(0);
  await clock.advance(300_000);
  assert.equal(loop.state.running, true);
  assert.equal(mostAtOnce, 1);

  finish();
  await clock.advance(0);
  assert.equal(loop.state.running, false);

  const closing = loop.close();
  finish?.();
  await closing;
});

test('after an outage the queue keeps going up without waiting out the interval', async () => {
  const clock = fakeClock();
  const directions = [];
  const outcomes = [
    summary({ pending: 250, push: { sent: 100, applied: 100, duplicate: 0, conflict: 0, error: 0, failed: null } }),
    summary({ pending: 150, push: { sent: 100, applied: 98, duplicate: 2, conflict: 0, error: 0, failed: null } }),
    summary({ pending: 0, push: { sent: 50, applied: 50, duplicate: 0, conflict: 0, error: 0, failed: null } }),
  ];

  const loop = createSyncLoop({
    config: CONFIG,
    logger: silent,
    run: async (direction) => {
      directions.push(direction);
      return { ok: true, problem: null, summary: outcomes.shift() ?? summary() };
    },
    ...clock,
  });

  loop.start();
  await clock.advance(0);
  await clock.advance(2_000);
  await clock.advance(2_000);
  // Queue empty now, so it is back to the ordinary interval.
  await clock.advance(2_000);

  assert.deepEqual(directions, ['both', 'push', 'push']);
  assert.equal(loop.state.pending, 0);

  await loop.close();
});

test('a dead line is logged once, not every thirty seconds, and again when it comes back', async () => {
  const clock = fakeClock();
  const logger = recordingLogger();
  let reachable = false;

  const loop = createSyncLoop({
    config: CONFIG,
    logger,
    run: async () => (reachable
      ? { ok: true, problem: null, summary: summary() }
      : { ok: false, problem: null, summary: summary({ ok: false, cloud_reachable: false, pending: 3 }) }),
    ...clock,
  });

  loop.start();
  await clock.advance(0);
  for (let i = 0; i < 6; i += 1) {
    await clock.advance(30_000);
  }

  assert.deepEqual(logger.lines, [
    ['warn', "[sync] The gym's server cannot be reached. Kiosks carry on from this PC. 3 waiting to go up."],
  ]);
  assert.equal(loop.state.consecutive_failures, 7);
  assert.equal(loop.state.cloud_reachable, false);

  // Still down ten minutes on: say so again, once.
  await clock.advance(600_000);
  assert.equal(logger.lines.length, 2);

  reachable = true;
  await clock.advance(30_000);
  assert.deepEqual(logger.lines.at(-1), ['info', "[sync] In step with the gym's server."]);
  assert.equal(loop.state.consecutive_failures, 0);

  await loop.close();
});

test('when the line comes back the queue goes up within seconds, and the server\'s changes come down with it', async () => {
  const clock = fakeClock();
  const runs = [];
  let reachable = true;
  let probes = 0;

  const loop = createSyncLoop({
    config: CONFIG,
    logger: silent,
    run: async (direction) => {
      runs.push([clock.now(), direction]);
      return reachable
        ? { ok: true, problem: null, summary: summary() }
        : { ok: false, problem: null, summary: summary({ ok: false, cloud_reachable: false, pending: 4 }) };
    },
    probe: async () => {
      probes += 1;
      return reachable;
    },
    ...clock,
  });

  loop.start();
  await clock.advance(0);
  const start = clock.now();
  assert.equal(probes, 0, 'no checking while the server answers');

  // The line drops just before the next send, half a minute on.
  reachable = false;
  await clock.advance(30_000);
  assert.deepEqual(runs.at(-1), [start + 30_000, 'push']);

  // Cut off: the cheap check runs every five seconds; PHP keeps its usual pace.
  await clock.advance(20_000);
  assert.equal(probes, 4);
  assert.equal(runs.length, 2);

  // Back. Within five seconds the check sees it and a full run goes both ways.
  reachable = true;
  await clock.advance(5_000);
  assert.deepEqual(runs.at(-1), [start + 55_000, 'both']);
  assert.equal(loop.state.cloud_reachable, true);

  // And the checking stops.
  const probesThen = probes;
  await clock.advance(60_000);
  assert.equal(probes, probesThen);

  await loop.close();
});

test('the reconnect check reads the server address from the app and treats a proxy error as no server', async () => {
  const config = { ...CONFIG, appDir: path.resolve('/gym-app') };
  const asked = [];
  const answer = { status: 200 };
  const probe = createCloudProbe({
    config,
    env: {},
    readFile: () => 'APP_ENV=production\nOFFLINE_CLOUD_URL="https://ironparadise.gyms.software/"\n',
    fetchImpl: async (url) => {
      asked.push(url);
      return answer;
    },
  });

  assert.equal(await probe(), true);
  assert.deepEqual(asked, ['https://ironparadise.gyms.software/up']);

  answer.status = 502;
  assert.equal(await probe(), false);

  const override = createCloudProbe({ config, env: { DATABASE_SYNC_CLOUD_URL: 'https://other.gyms.software' }, readFile: () => '', fetchImpl: async (url) => { asked.push(url); return { status: 200 }; } });
  assert.equal(await override(), true);
  assert.equal(asked.at(-1), 'https://other.gyms.software/up');

  const notActivated = createCloudProbe({ config, env: {}, readFile: () => 'APP_ENV=production\n', fetchImpl: async () => ({ status: 200 }) });
  assert.equal(await notActivated(), false);

  const down = createCloudProbe({ config, env: {}, readFile: () => 'OFFLINE_CLOUD_URL=https://x.gyms.software', fetchImpl: async () => { throw new TypeError('fetch failed'); } });
  assert.equal(await down(), false);
});

test('sync now runs straight away, and is not lost when asked for in the middle of a run', async () => {
  const clock = fakeClock();
  const directions = [];
  let finish = null;

  const loop = createSyncLoop({
    config: CONFIG,
    logger: silent,
    run: (direction) => new Promise((resolve) => {
      directions.push(direction);
      finish = () => resolve({ ok: true, problem: null, summary: summary() });
    }),
    ...clock,
  });

  loop.start();
  await clock.advance(0);
  finish();
  await clock.advance(0);
  assert.deepEqual(directions, ['both']);

  // Idle: runs now rather than at the next interval.
  loop.syncNow();
  await clock.advance(0);
  assert.deepEqual(directions, ['both', 'both']);

  // Busy: remembered, and run as soon as this one ends.
  loop.syncNow();
  finish();
  await clock.advance(0);
  assert.deepEqual(directions, ['both', 'both', 'both']);

  finish();
  await loop.close();
});

// ---------------------------------------------------------------------------
// Status API
// ---------------------------------------------------------------------------

test('status server reports the loop, accepts sync now, and 404s the rest', async () => {
  let asked = 0;
  const loop = {
    state: { running: false, cloud_reachable: false, pending: 12, stuck: 1, problem: null, consecutive_failures: 4 },
    syncNow: () => {
      asked += 1;
    },
  };

  const server = createStatusServer({ loop, logger: silent });
  await listenAsync(server, 0, '127.0.0.1');
  const baseUrl = `http://127.0.0.1:${server.address().port}`;

  try {
    const health = await fetch(`${baseUrl}/health`);
    assert.equal(health.status, 200);
    assert.deepEqual(await health.json(), {
      success: true,
      status: 'ok',
      cloud_reachable: false,
      pending: 12,
      stuck: 1,
      problem: null,
    });

    const status = await (await fetch(`${baseUrl}/status`)).json();
    assert.equal(status.consecutive_failures, 4);

    const now = await fetch(`${baseUrl}/sync`, { method: 'POST' });
    assert.equal(now.status, 202);
    assert.equal(asked, 1);

    assert.equal((await fetch(`${baseUrl}/sync`)).status, 404);
    assert.equal((await fetch(`${baseUrl}/other`)).status, 404);
  } finally {
    await new Promise((resolve) => server.close(resolve));
  }
});

// ---------------------------------------------------------------------------
// Starting the real process. `node` stands in for PHP: both are handed the word
// "artisan" and run the file of that name in the app folder.
// ---------------------------------------------------------------------------

function appFolderWith(artisanSource) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'kiosk-sync-test-'));
  fs.writeFileSync(path.join(dir, 'artisan'), artisanSource);
  return dir;
}

test('a taken status port costs the status page, not the syncing, and never the other components', async () => {
  const { startDatabaseSync } = await import('../src/sync/index.mjs');

  const blocker = createStatusServer({ loop: { state: {}, syncNow() {} }, logger: silent });
  await listenAsync(blocker, 0, '127.0.0.1');
  const taken = blocker.address().port;

  const logger = recordingLogger();
  let component = null;

  try {
    // Must not throw: index.mjs would otherwise take the fingerprint reader and the
    // turnstile down with it.
    component = await startDatabaseSync({
      env: {
        DATABASE_SYNC_STATUS_PORT: String(taken),
        DATABASE_SYNC_STATUS_HOST: '127.0.0.1',
        DATABASE_SYNC_APP_DIR: '',
      },
      logger,
    });

    assert.equal(component.server, null);
    assert.equal(component.name, 'database sync');

    const complaint = logger.lines.find(([, line]) => line.includes('Status page unavailable'));
    assert.ok(complaint, `expected a line about the status page, got: ${JSON.stringify(logger.lines)}`);
    assert.equal(complaint[0], 'error');

    // The loop is running regardless — that is the part the gym is owed.
    assert.ok(logger.lines.some(([, line]) => line.includes('Sending every')));
  } finally {
    await component?.close();
    await new Promise((resolve) => blocker.close(resolve));
  }
});

test('runArtisan runs the command in the app folder and hands back what it printed', async () => {
  const appDir = appFolderWith(`
    console.log('noise');
    console.log(JSON.stringify({ offline_sync: 1, ok: true, args: process.argv.slice(2), cwd: process.cwd(), leaked: process.env.LEAK ?? null }));
  `);

  try {
    const result = await runArtisan({
      phpPath: process.execPath,
      appDir,
      args: ['offline:sync', '--json'],
      timeoutMs: 20_000,
      env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot },
    });

    assert.equal(result.code, 0);
    assert.equal(result.timedOut, false);

    const printed = parseSyncSummary(result.stdout);
    assert.deepEqual(printed.args, ['offline:sync', '--json', '--no-interaction']);
    assert.equal(fs.realpathSync(printed.cwd), fs.realpathSync(appDir));
    assert.equal(printed.leaked, null);
  } finally {
    fs.rmSync(appDir, { recursive: true, force: true });
  }
});

test('runArtisan stops a run that hangs, and reports a PHP that is not there', async () => {
  const appDir = appFolderWith('setTimeout(() => {}, 60_000);');

  try {
    const hung = await runArtisan({ phpPath: process.execPath, appDir, args: ['offline:sync'], timeoutMs: 300 });
    assert.equal(hung.timedOut, true);

    const missing = await runArtisan({
      phpPath: path.join(appDir, 'no-such-php.exe'),
      appDir,
      args: ['offline:sync'],
      timeoutMs: 5_000,
    });
    assert.equal(typeof missing.spawnError, 'string');
    assert.notEqual(missing.spawnError, '');
  } finally {
    fs.rmSync(appDir, { recursive: true, force: true });
  }
});
