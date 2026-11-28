import fs from 'node:fs';
import path from 'node:path';

/**
 * The legacy on-disk enrollment store (`enrollments.json`).
 *
 * Shape: `{ gyms: { "<gymId>": { users: { "<userId>": { templates: [...], updated_at } } } } }`.
 * Laravel now keeps enrollments in MySQL and sends candidates with each identify/verify
 * request; this file is only consulted when a request arrives without them.
 */
export function createEnrollmentStore({ filePath, logger = console }) {
  function load() {
    try {
      const parsed = JSON.parse(fs.readFileSync(filePath, 'utf8'));
      if (!parsed || typeof parsed !== 'object' || !parsed.gyms || typeof parsed.gyms !== 'object') {
        return { gyms: {} };
      }

      return parsed;
    } catch {
      return { gyms: {} };
    }
  }

  function save(db) {
    try {
      fs.mkdirSync(path.dirname(filePath), { recursive: true });
      fs.writeFileSync(filePath, JSON.stringify(db, null, 2), 'utf8');
    } catch (error) {
      const message = error instanceof Error ? error.message : String(error);
      logger.error(`Failed to save fingerprint enrollment database at ${filePath}: ${message}`);
      throw new Error(`Failed to save fingerprint enrollment database: ${message}`);
    }
  }

  /** Users of one gym as `{ [userId]: { templates } }`, or an empty object. */
  function usersOf(gymId) {
    return load().gyms[String(gymId)]?.users ?? {};
  }

  return { filePath, load, save, usersOf };
}
