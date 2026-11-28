import fs from 'node:fs';
import path from 'node:path';

import { isLogFileName } from '../logger.mjs';

export const FINGERPRINT_LOG_NAME = 'fingerprint-service';
const DEFAULT_TAIL_BYTES = 512 * 1024;

export function parseLogOffset(value) {
  if (value == null || String(value).trim() === '') {
    return null;
  }

  const offset = Number(value);
  if (!Number.isFinite(offset) || offset < 0) {
    return 0;
  }

  return Math.floor(offset);
}

/**
 * Read access to the daily fingerprint log files, used by Laravel's `fingerprint:sync-logs`
 * through `GET /logs` and `GET /logs/read`.
 */
export function createServiceLogReader({ dir, name = FINGERPRINT_LOG_NAME, tailBytes = DEFAULT_TAIL_BYTES }) {
  const maxTailBytes = Number.isFinite(tailBytes) && tailBytes > 0 ? tailBytes : DEFAULT_TAIL_BYTES;

  function isSafeFileName(file) {
    return isLogFileName(name, file);
  }

  function list() {
    if (!fs.existsSync(dir)) {
      return [];
    }

    return fs.readdirSync(dir)
      .filter(isSafeFileName)
      .map((file) => {
        const stat = fs.statSync(path.join(dir, file));
        return {
          file,
          size: stat.size,
          modified_at: stat.mtime.toISOString(),
        };
      })
      .sort((a, b) => b.file.localeCompare(a.file));
  }

  /**
   * Read one log file: the whole file (`full`), everything from a byte `offset`, or the
   * last `tailBytes` bytes. Throws errors carrying `statusCode` 400 or 404.
   */
  function read(file, { full = false, offset = null } = {}) {
    if (!isSafeFileName(file)) {
      throw httpError(400, 'Invalid filename');
    }

    const filePath = path.join(dir, file);
    if (!fs.existsSync(filePath) || !fs.statSync(filePath).isFile()) {
      throw httpError(404, 'File not found');
    }

    const size = fs.statSync(filePath).size;

    if (full) {
      return {
        content: fs.readFileSync(filePath, 'utf8'),
        truncated: false,
        fromOffset: 0,
        nextOffset: size,
      };
    }

    const start = offset !== null
      ? Math.min(Math.max(0, offset), size)
      : Math.max(0, size - maxTailBytes);

    return {
      content: readRange(filePath, start, size - start),
      truncated: offset === null && start > 0,
      fromOffset: start,
      nextOffset: size,
    };
  }

  return { dir, name, isSafeFileName, list, read };
}

function readRange(filePath, start, length) {
  const fd = fs.openSync(filePath, 'r');
  try {
    const buffer = Buffer.alloc(length);
    fs.readSync(fd, buffer, 0, length, start);
    return buffer.toString('utf8');
  } finally {
    fs.closeSync(fd);
  }
}

function httpError(statusCode, message) {
  const error = new Error(message);
  error.statusCode = statusCode;
  return error;
}
