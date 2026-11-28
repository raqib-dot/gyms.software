import crypto from 'node:crypto';
import http from 'node:http';

import { readJsonBody, sendJson } from '../http.mjs';
import {
  candidatesToUsers,
  enrollmentIdFor,
  identificationDecision,
  normalizeCandidates,
  normalizeTemplates,
} from './matching.mjs';
import { parseLogOffset } from './service-logs.mjs';

const REQUEST_BODY_LIMIT_BYTES = 2_000_000;

// /identify carries every enrolled member of the gym as candidates in one request: up to
// three FMDs each, roughly 1 to 2 KB of JSON per template. 2 MB ran out somewhere between
// 700 and 1,500 members, and from then on every fingerprint sign-in at that gym failed.
// 64 MB covers more than 10,000 members and stays under the 100 MB a Cloudflare tunnel takes.
export const IDENTIFY_BODY_LIMIT_BYTES = 64 * 1024 * 1024;
const NEAR_LIMIT_WARNING_INTERVAL_MS = 60 * 60 * 1000;

/**
 * The HTTP "biometric engine" Laravel's BiometricService talks to.
 *
 * Every route needs `Authorization: Bearer <apiKey>` unless `allowNoAuth` is set.
 * Response shapes are consumed by Laravel and must stay stable.
 */
export function createEngineServer({
  apiKey,
  allowNoAuth = false,
  scanner,
  matcher,
  enrollments,
  serviceLogs,
  defaultThreshold,
  defaultMargin,
  identifyBodyLimitBytes = IDENTIFY_BODY_LIMIT_BYTES,
  logger = console,
}) {
  const requireAuth = (request) => {
    if (allowNoAuth) {
      return true;
    }

    return safeTimingEquals(request.headers.authorization || '', `Bearer ${apiKey}`);
  };

  let nearLimitWarnedAt = -Infinity;
  // Past the limit every fingerprint sign-in at the gym is refused, so say so while there
  // is still room. At most once an hour: every sign-in at that gym is the same size.
  const warnWhenNearTheLimit = (bodyBytes) => {
    if (bodyBytes === null || bodyBytes <= identifyBodyLimitBytes / 2 || Date.now() - nearLimitWarnedAt < NEAR_LIMIT_WARNING_INTERVAL_MS) {
      return;
    }
    nearLimitWarnedAt = Date.now();
    logger.warn(
      `[identify] A fingerprint sign-in sent ${megabytes(bodyBytes)} MB of enrolled fingerprints, more than half the `
      + `${megabytes(identifyBodyLimitBytes)} MB this engine accepts. Past that, fingerprint sign-in stops working at this gym.`,
    );
  };

  const thresholdFrom = (body) => (typeof body?.threshold === 'number' ? body.threshold : defaultThreshold);
  const marginFrom = (body) => (typeof body?.margin === 'number' ? body.margin : defaultMargin);

  // Candidates in the request take precedence over the on-disk store.
  const usersFor = (body) => {
    const candidatesProvided = Array.isArray(body?.candidates);
    const users = candidatesProvided
      ? candidatesToUsers(normalizeCandidates(body.candidates))
      : enrollments.usersOf(body.gym_id);

    return { users, source: candidatesProvided ? 'request' : 'enrollments.json' };
  };

  return http.createServer(async (request, response) => {
    try {
      const url = new URL(request.url, 'http://localhost');
      const { method } = request;
      const route = `${method} ${url.pathname}`;

      // Don't advertise endpoints on the root path.
      if (route === 'GET /' || route === 'GET /index.html') {
        sendJson(response, 404, { success: false, error: 'Not found' });
        return;
      }

      if (!requireAuth(request)) {
        sendJson(response, 401, { success: false, error: 'Unauthorized' });
        return;
      }

      if (route === 'GET /health') {
        sendJson(response, 200, {
          status: 'ok',
          scanner_connected: scanner.ready,
          sdk_version: scanner.version,
          timestamp: Date.now(),
        });
        return;
      }

      if (route === 'GET /logs') {
        sendJson(response, 200, {
          success: true,
          files: serviceLogs.list(),
          log_dir: serviceLogs.dir,
        });
        return;
      }

      if (route === 'GET /logs/read') {
        const file = url.searchParams.get('file') || '';
        const full = ['1', 'true'].includes(url.searchParams.get('full'));
        const offset = parseLogOffset(url.searchParams.get('offset'));

        try {
          const result = serviceLogs.read(file, { full, offset });
          sendJson(response, 200, {
            success: true,
            file,
            content: result.content,
            truncated: result.truncated,
            from_offset: result.fromOffset,
            next_offset: result.nextOffset,
          });
        } catch (error) {
          sendJson(response, error?.statusCode || 500, { success: false, error: messageOf(error) });
        }
        return;
      }

      if (route === 'POST /capture') {
        const body = await readJsonBody(request, REQUEST_BODY_LIMIT_BYTES);
        const timeoutMs = parseCaptureTimeoutMs(body?.timeout);

        try {
          scanner.initialize();
          const result = await scanner.capture(timeoutMs);
          sendJson(response, 200, {
            success: true,
            template: result.template,
            quality_score: result.quality ?? null,
            mode: result.mode,
            timeout: timeoutMs / 1000,
          });
        } catch (error) {
          sendJson(response, 503, { success: false, error: error?.error || messageOf(error) });
        }
        return;
      }

      if (route === 'POST /enroll') {
        const body = await readJsonBody(request, REQUEST_BODY_LIMIT_BYTES);
        const gymId = body?.gym_id;
        const userId = body?.user_id;
        const templates = normalizeTemplates(body?.fingerprint_template ?? body?.fingerprint_templates ?? body?.templates);

        if (!gymId || !userId || templates.length === 0) {
          sendJson(response, 400, { success: false, error: 'gym_id, user_id and fingerprint_template are required' });
          return;
        }

        // Enrollment persistence lives in MySQL (Laravel users.biometric_template).
        sendJson(response, 200, {
          success: true,
          enrollment_id: enrollmentIdFor(gymId, userId),
          quality_score: null,
          persisted: false,
        });
        return;
      }

      if (route === 'POST /identify') {
        const body = await readJsonBody(request, identifyBodyLimitBytes);
        const probe = body?.fingerprint_template;

        if (!body?.gym_id || !probe) {
          sendJson(response, 400, { success: false, error: 'gym_id and fingerprint_template are required' });
          return;
        }

        const threshold = thresholdFrom(body);
        const margin = marginFrom(body);
        const { users, source } = usersFor(body);
        const scoringStarted = performance.now();
        const scored = matcher.scoreUsers(users, probe);
        const scoringMs = Math.round(performance.now() - scoringStarted);
        const decision = identificationDecision(scored, { threshold, margin });
        const bodyBytes = contentLengthOf(request);

        logger.log('[DEBUG] Identification decision:', {
          // How close this gym is to the body limit, and how long matching held up
          // everything else this process does (turnstile unlocks included).
          bodyBytes,
          scoringMs,
          // Users we were asked to consider (even without templates) vs users actually scored.
          userCount: Object.keys(users).length,
          candidateCount: decision.candidateCount,
          bestUserId: decision.bestUserId,
          bestScore: decision.bestScore,
          secondBestUserId: decision.secondBestUserId,
          secondBest: decision.secondBestScore,
          threshold,
          margin,
          passesMargin: decision.passesMargin,
          identified: decision.identified,
          ambiguous: decision.ambiguous,
          ambiguousUserIds: decision.ambiguousUserIds,
        });
        warnWhenNearTheLimit(bodyBytes);

        sendJson(response, 200, {
          identified: decision.identified,
          ambiguous: decision.ambiguous,
          ambiguous_user_ids: decision.ambiguousUserIds,
          best_user_id: decision.bestUserId,
          user_id: decision.identified ? decision.bestUserId : null,
          match_score: decision.bestScore,
          second_best_user_id: decision.secondBestUserId,
          second_best_score: decision.secondBestScore,
          threshold,
          margin,
          candidate_source: source,
        });
        return;
      }

      // Calibration endpoint: per-candidate scores with the matching method breakdown.
      if (route === 'POST /debug/identify-scores') {
        const body = await readJsonBody(request, identifyBodyLimitBytes);
        const probe = body?.fingerprint_template;

        if (!body?.gym_id || !probe) {
          sendJson(response, 400, { success: false, error: 'gym_id and fingerprint_template are required' });
          return;
        }

        const threshold = thresholdFrom(body);
        const margin = marginFrom(body);
        const { users, source } = usersFor(body);
        const scored = matcher.scoreUsers(users, probe);
        const decision = identificationDecision(scored, { threshold, margin });

        sendJson(response, 200, {
          success: true,
          identified: decision.identified,
          threshold,
          margin,
          best_user_id: decision.identified ? decision.bestUserId : null,
          best_score: decision.bestScore,
          second_best_score: decision.secondBestScore,
          candidates: scored,
          candidate_source: source,
        });
        return;
      }

      if (route === 'POST /verify') {
        const body = await readJsonBody(request, REQUEST_BODY_LIMIT_BYTES);
        const gymId = body?.gym_id;
        const enrollmentId = body?.enrollment_id;
        const probe = body?.fingerprint_template;
        const threshold = thresholdFrom(body);
        const margin = marginFrom(body);

        const templatesRaw = body?.enrolled_templates ?? body?.templates;
        const templatesProvided = templatesRaw != null;

        if (!gymId || (!enrollmentId && !templatesProvided) || !probe) {
          sendJson(response, 400, { success: false, error: 'gym_id, enrollment_id (or enrolled_templates) and fingerprint_template are required' });
          return;
        }

        let templates;
        let source;

        if (templatesProvided) {
          templates = normalizeTemplates(templatesRaw);
          source = 'request';
        } else {
          const userId = String(enrollmentId).split(':')[2] ?? null;
          templates = userId ? normalizeTemplates(enrollments.usersOf(gymId)[userId]?.templates) : [];
          source = 'enrollments.json';
        }

        let best = 0.0;
        for (const template of templates) {
          best = Math.max(best, matcher.matchScore(template, probe));
        }

        sendJson(response, 200, { verified: templates.length > 0 && best >= threshold, match_score: best, threshold, margin, candidate_source: source });
        return;
      }

      // Remove enrollments for user IDs Laravel no longer knows about.
      if (route === 'POST /cleanup/orphaned-enrollments') {
        const body = await readJsonBody(request, REQUEST_BODY_LIMIT_BYTES);
        const gymId = body?.gym_id;

        if (!gymId) {
          sendJson(response, 400, { success: false, error: 'gym_id is required' });
          return;
        }

        const keep = new Set(
          (Array.isArray(body?.keep_user_ids) ? body.keep_user_ids : [])
            .map((value) => Number(value))
            .filter((value) => Number.isInteger(value) && value > 0)
            .map((value) => String(value)),
        );

        const db = enrollments.load();
        const gymKey = String(gymId);
        const gym = db.gyms[gymKey] || { users: {} };
        const users = gym.users || {};

        const removed = [];
        for (const userId of Object.keys(users)) {
          if (!keep.has(String(userId))) {
            removed.push(Number(userId));
            delete users[userId];
          }
        }

        gym.users = users;
        db.gyms[gymKey] = gym;
        enrollments.save(db);

        const sample = removed.slice(0, 100);

        sendJson(response, 200, {
          success: true,
          gym_id: Number(gymId),
          removed_count: removed.length,
          removed_user_ids_sample: sample,
          removed_user_ids_truncated: removed.length > sample.length,
          remaining_count: Object.keys(users).length,
        });
        return;
      }

      // Destructive: wipe every enrollment for this gym.
      if (route === 'POST /reset/enrollments') {
        const body = await readJsonBody(request, REQUEST_BODY_LIMIT_BYTES);
        const gymId = body?.gym_id;

        if (!gymId) {
          sendJson(response, 400, { success: false, error: 'gym_id is required' });
          return;
        }

        const db = enrollments.load();
        const gymKey = String(gymId);
        const removedCount = Object.keys(db.gyms[gymKey]?.users || {}).length;

        db.gyms[gymKey] = { users: {} };
        enrollments.save(db);

        sendJson(response, 200, {
          success: true,
          gym_id: Number(gymId),
          removed_count: removedCount,
          remaining_count: 0,
        });
        return;
      }

      sendJson(response, 404, { success: false, error: 'Not found' });
    } catch (error) {
      logger.error('HTTP engine error:', error);
      // 413 for a body over the limit, so Laravel logs why instead of a connection reset.
      const status = Number.isInteger(error?.statusCode) ? error.statusCode : 500;
      sendJson(response, status, { success: false, error: messageOf(error) });
    }
  });
}

/** Capture timeout in ms from a seconds value, clamped to 1..60 (default 30). */
export function parseCaptureTimeoutMs(value) {
  const raw = value == null || String(value).trim() === '' ? 30 : Number(value);
  const seconds = Number.isFinite(raw) ? raw : 30;

  return Math.round(Math.max(1, Math.min(60, seconds)) * 1000);
}

function safeTimingEquals(a, b) {
  const aBuffer = Buffer.from(String(a));
  const bBuffer = Buffer.from(String(b));
  if (aBuffer.length !== bBuffer.length) {
    return false;
  }

  return crypto.timingSafeEqual(aBuffer, bBuffer);
}

function messageOf(error) {
  return error instanceof Error ? error.message : String(error?.message ?? error);
}

function contentLengthOf(request) {
  const value = Number.parseInt(String(request.headers['content-length'] ?? ''), 10);

  return Number.isFinite(value) && value >= 0 ? value : null;
}

function megabytes(bytes) {
  return (bytes / (1024 * 1024)).toFixed(1);
}
