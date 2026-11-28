import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/** Absolute path of the kiosk-service directory (the folder holding package.json). */
export const APP_ROOT = fileURLToPath(new URL('..', import.meta.url));

/**
 * Load KEY=value lines from a dotenv file into `env`.
 *
 * Keys that already hold a non-empty value are left alone, so anything exported by the
 * shell, Task Scheduler or an installer always wins over the file. Returns the keys set.
 */
export function loadDotEnvFile(filePath, env = process.env) {
  if (!fs.existsSync(filePath)) {
    return [];
  }

  const loaded = [];
  const lines = fs.readFileSync(filePath, 'utf8').split(/\r?\n/);

  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) {
      continue;
    }

    const separator = trimmed.indexOf('=');
    if (separator <= 0) {
      continue;
    }

    const key = trimmed.slice(0, separator).trim();
    if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) {
      continue;
    }

    if (env[key] != null && String(env[key]).trim() !== '') {
      continue;
    }

    env[key] = unquote(trimmed.slice(separator + 1).trim());
    loaded.push(key);
  }

  return loaded;
}

/**
 * Load `kiosk-service/.env`, then the repository root `.env` one directory up.
 *
 * The root file is the Laravel one. Reading it lets a development machine that runs
 * Laravel and this service side by side share values such as BIOMETRIC_MATCH_THRESHOLD.
 * On a kiosk PC there is normally no parent `.env`, and that step is skipped.
 */
export function loadEnvironment({ env = process.env, appRoot = APP_ROOT, logger = console } = {}) {
  const files = [
    path.join(appRoot, '.env'),
    path.resolve(appRoot, '..', '.env'),
  ];

  const loaded = [];

  for (const file of files) {
    const keys = loadDotEnvFile(file, env);
    if (keys.length > 0) {
      logger.info?.(`[env] Loaded ${keys.length} value(s) from ${file}`);
      loaded.push({ file, keys });
    }
  }

  return loaded;
}

export function envString(name, fallback, env = process.env) {
  const raw = env[name];
  if (raw == null || String(raw).trim() === '') {
    return fallback;
  }

  return String(raw).trim();
}

export function envFlag(name, fallback, env = process.env) {
  const raw = envString(name, null, env);
  if (raw === null) {
    return fallback;
  }

  return ['1', 'true', 'yes', 'on'].includes(raw.toLowerCase());
}

export function envInt(name, fallback, env = process.env) {
  const raw = envString(name, null, env);
  if (raw === null) {
    return fallback;
  }

  const value = Number.parseInt(raw, 10);
  return Number.isFinite(value) ? value : fallback;
}

export function envFloat(name, fallback, env = process.env) {
  const raw = envString(name, null, env);
  if (raw === null) {
    return fallback;
  }

  const value = Number.parseFloat(raw);
  return Number.isFinite(value) ? value : fallback;
}

function unquote(value) {
  if (
    (value.startsWith('"') && value.endsWith('"'))
    || (value.startsWith("'") && value.endsWith("'"))
  ) {
    return value.slice(1, -1);
  }

  return value;
}
