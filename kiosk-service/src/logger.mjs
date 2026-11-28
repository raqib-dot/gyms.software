import fs from 'node:fs';
import path from 'node:path';

const LEVELS = {
  log: 'INFO',
  info: 'INFO',
  warn: 'WARN',
  error: 'ERROR',
  debug: 'DEBUG',
};

const DEFAULT_RETENTION_DAYS = 30;

export function localDateStamp(date = new Date()) {
  return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`;
}

export function formatLogTimestamp(date = new Date()) {
  const offsetMinutes = -date.getTimezoneOffset();
  const sign = offsetMinutes >= 0 ? '+' : '-';
  const absOffset = Math.abs(offsetMinutes);
  const offset = `${sign}${pad2(Math.floor(absOffset / 60))}:${pad2(absOffset % 60)}`;

  return `${localDateStamp(date)} ${pad2(date.getHours())}:${pad2(date.getMinutes())}:${pad2(date.getSeconds())}.${pad3(date.getMilliseconds())} ${offset}`;
}

/** Daily log file name for a component, e.g. `fingerprint-service-2026-09-05.log`. */
export function logFileName(name, date = new Date()) {
  return `${name}-${localDateStamp(date)}.log`;
}

/** True when `file` is a bare daily log file name for `name` (no path parts, no traversal). */
export function isLogFileName(name, file) {
  const value = String(file || '').trim();

  return value !== ''
    && value === path.basename(value)
    && !value.includes('..')
    && new RegExp(`^${escapeRegExp(name)}-\\d{4}-\\d{2}-\\d{2}\\.log$`).test(value);
}

/**
 * A console-compatible logger that also appends every line to `<dir>/<name>-<date>.log`.
 *
 * Each component gets its own file name so the Laravel log sync, which downloads
 * `fingerprint-service-*.log`, keeps receiving exactly the fingerprint lines it did before.
 * Files older than `retentionDays` with the same name prefix are removed once a day.
 */
export function createFileLogger({ name, dir, retentionDays = DEFAULT_RETENTION_DAYS, output = console, now = () => new Date() }) {
  if (!name || !dir) {
    throw new Error('createFileLogger requires a name and a directory.');
  }

  let lastPruneDate = null;

  const prune = (date) => {
    const today = localDateStamp(date);
    if (lastPruneDate === today) {
      return;
    }
    lastPruneDate = today;

    const days = Number.isFinite(retentionDays) && retentionDays > 0 ? retentionDays : DEFAULT_RETENTION_DAYS;
    const cutoff = date.getTime() - (days * 24 * 60 * 60 * 1000);

    try {
      for (const file of fs.readdirSync(dir)) {
        if (!isLogFileName(name, file)) {
          continue;
        }

        const filePath = path.join(dir, file);
        if (fs.statSync(filePath).mtimeMs < cutoff) {
          fs.unlinkSync(filePath);
        }
      }
    } catch (error) {
      output.warn?.(`Failed to prune old ${name} logs: ${messageOf(error)}`);
    }
  };

  const append = (level, args) => {
    try {
      fs.mkdirSync(dir, { recursive: true });
      const date = now();
      const message = args.map(serializeLogArg).join(' ');
      fs.appendFileSync(path.join(dir, logFileName(name, date)), `[${formatLogTimestamp(date)}] [${level}] ${message}\n`, 'utf8');
      prune(date);
    } catch (error) {
      output.error?.(`Failed to write ${name} log: ${messageOf(error)}`);
    }
  };

  const logger = { name, dir };

  for (const [method, level] of Object.entries(LEVELS)) {
    logger[method] = (...args) => {
      append(level, args);
      (output[method] ?? output.log)?.(...args);
    };
  }

  return logger;
}

function serializeLogArg(arg) {
  if (arg instanceof Error) {
    return arg.stack || arg.message;
  }
  if (typeof arg === 'string') {
    return arg;
  }
  if (arg == null) {
    return String(arg);
  }
  try {
    return JSON.stringify(arg, null, 2);
  } catch {
    return String(arg);
  }
}

function messageOf(error) {
  return error instanceof Error ? error.message : String(error);
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function pad2(value) {
  return String(value).padStart(2, '0');
}

function pad3(value) {
  return String(value).padStart(3, '0');
}
