import { spawn as nodeSpawn } from 'node:child_process';

const OUTPUT_LIMIT_BYTES = 65_536;

/**
 * Run one `php artisan …` command in the hub's Laravel app and wait for it to finish.
 *
 * Never rejects. A PHP that is missing, a folder that is not there and a run that hangs
 * are all ordinary outcomes on a gym PC, so they come back as a result the caller can
 * report instead of an exception that would stop the loop.
 */
export function runArtisan({ phpPath, appDir, args, timeoutMs, env = process.env, spawn = nodeSpawn }) {
  return new Promise((resolve) => {
    const startedAt = Date.now();
    let stdout = '';
    let stderr = '';
    let timedOut = false;
    let settled = false;

    const finish = (result) => {
      if (settled) {
        return;
      }
      settled = true;
      clearTimeout(timer);
      resolve({ stdout, stderr, timedOut, durationMs: Date.now() - startedAt, ...result });
    };

    let child;
    try {
      child = spawn(phpPath, ['artisan', ...args, '--no-interaction'], {
        cwd: appDir,
        env,
        windowsHide: true,
        stdio: ['ignore', 'pipe', 'pipe'],
      });
    } catch (error) {
      finish({ code: null, spawnError: messageOf(error) });
      return;
    }

    // A PHP stuck on a dead socket would otherwise hold the loop for good, and the
    // gym's takings would sit on the PC until somebody restarted the service.
    const timer = setTimeout(() => {
      timedOut = true;
      child.kill();
    }, timeoutMs);

    child.stdout?.on('data', (chunk) => {
      stdout = keepTail(stdout + chunk.toString('utf8'));
    });
    child.stderr?.on('data', (chunk) => {
      stderr = keepTail(stderr + chunk.toString('utf8'));
    });

    child.on('error', (error) => finish({ code: null, spawnError: messageOf(error) }));
    child.on('close', (code) => finish({ code, spawnError: null }));
  });
}

/**
 * The machine-readable line `offline:sync --json` prints, or null when there is none.
 *
 * Read from the end: PHP warnings and deprecation notices land above it, never below.
 */
export function parseSyncSummary(stdout) {
  const lines = String(stdout ?? '').split(/\r?\n/);

  for (let index = lines.length - 1; index >= 0; index -= 1) {
    const line = lines[index].trim();
    if (!line.startsWith('{')) {
      continue;
    }

    try {
      const parsed = JSON.parse(line);
      if (parsed && typeof parsed === 'object' && parsed.offline_sync === 1) {
        return parsed;
      }
    } catch {
      // Not ours. Keep looking.
    }
  }

  return null;
}

function keepTail(text) {
  return text.length > OUTPUT_LIMIT_BYTES ? text.slice(-OUTPUT_LIMIT_BYTES) : text;
}

function messageOf(error) {
  return error instanceof Error ? error.message : String(error);
}
