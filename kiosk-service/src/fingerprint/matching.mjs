/**
 * Template matching.
 *
 * Hardware templates are base64 ANSI 378 FMDs and are compared with the DigitalPersona
 * SDK (dpfj_compare) when the addon is loaded. Simulation templates are comma separated
 * byte lists and fall back to a byte-level comparison, as does anything the SDK rejects.
 */

// dpfj_compare returns a dissimilarity that is a false-match probability scaled to
// INT_MAX (DPFJ_PROBABILITY_ONE). Lower means more similar.
//   FAR 1:10,000  -> dissimilarity ~= 214,748
//   FAR 1:100,000 -> dissimilarity ~= 21,474
// score = 1 / (1 + (dissimilarity / SCALE)^EXPONENT). With SCALE 100,000 the default 0.92
// threshold sits at ~13,000, so borderline same-finger captures retry instead of being
// accepted silently. Observed on the URU 4500: genuine 0-40,000, impostor >= 800,000,000.
const SDK_DISSIMILARITY_SCALE = 100000;
const SDK_DISSIMILARITY_EXPONENT = 1.2;
const SDK_NO_MATCH_SENTINEL = 1000000000;
const MIN_COMPARABLE_BYTES = 64;

export function templateToBytes(template) {
  const value = String(template || '').trim();
  if (!value) {
    return null;
  }

  if (value.includes(',')) {
    const bytes = [];
    for (const part of value.split(',').map((item) => item.trim())) {
      if (!part || !/^\d+$/.test(part)) {
        return null;
      }
      const byte = Number(part);
      if (!Number.isInteger(byte) || byte < 0 || byte > 255) {
        return null;
      }
      bytes.push(byte);
    }
    return bytes;
  }

  const buffer = Buffer.from(value, 'base64');
  if (!buffer.length) {
    return null;
  }

  return Array.from(buffer.values());
}

export function clamp01(value) {
  if (!Number.isFinite(value)) {
    return 0;
  }

  return Math.max(0, Math.min(1, value));
}

/** Map a dpfj_compare dissimilarity onto a 0..1 match score. */
export function dissimilarityToScore(dissimilarity) {
  if (dissimilarity === 0) {
    return 1.0;
  }
  if (dissimilarity >= SDK_NO_MATCH_SENTINEL) {
    return 0.0;
  }

  return clamp01(1.0 / (1.0 + Math.pow(dissimilarity / SDK_DISSIMILARITY_SCALE, SDK_DISSIMILARITY_EXPONENT)));
}

/** Byte-level comparison for simulation templates or when the SDK is unavailable. */
export function byteComparisonScore(enrolledTemplate, probeTemplate) {
  const a = templateToBytes(enrolledTemplate);
  const b = templateToBytes(probeTemplate);
  if (!a || !b) {
    return { score: 0.0, details: null };
  }

  const n = Math.min(a.length, b.length);
  if (n < MIN_COMPARABLE_BYTES) {
    return { score: 0.0, details: null };
  }

  const isCsv = String(enrolledTemplate).includes(',') || String(probeTemplate).includes(',');
  // Base64 FMDs tend to be noisier; use slightly larger tolerances, but also include a strict bucket.
  const tolerances = isCsv ? [4, 8, 12] : [8, 16, 24];

  let closeStrict = 0;
  let closeMid = 0;
  let closeLoose = 0;
  let quantMatch = 0;
  let absDiffSum = 0;

  for (let i = 0; i < n; i++) {
    const diff = Math.abs(a[i] - b[i]);
    absDiffSum += diff;

    if (diff <= tolerances[0]) closeStrict++;
    if (diff <= tolerances[1]) closeMid++;
    if (diff <= tolerances[2]) closeLoose++;

    // Coarse agreement (16 bins). Intentionally strict-ish; helps separation.
    if ((a[i] >> 4) === (b[i] >> 4)) quantMatch++;
  }

  const strictFrac = closeStrict / n;
  const midFrac = closeMid / n;
  const looseFrac = closeLoose / n;
  const quantFrac = quantMatch / n;
  const absSim = 1 - ((absDiffSum / n) / 255);

  // Weighted blend: emphasise strict closeness and quantised agreement for candidate separation.
  const raw = (0.42 * strictFrac)
    + (0.22 * midFrac)
    + (0.10 * looseFrac)
    + (0.16 * quantFrac)
    + (0.10 * absSim);

  return {
    score: clamp01(raw),
    details: {
      method: 'byte_comparison',
      n,
      is_csv: isCsv,
      tolerances,
      strict: strictFrac,
      mid: midFrac,
      loose: looseFrac,
      quant: quantFrac,
      abs_sim: absSim,
    },
  };
}

/**
 * Build a matcher. `verifyFmd(enrolledBuffer, probeBuffer)` should return the addon's
 * `{ dissimilarity, falsematch_rate, match_score }` or null when the addon is not loaded.
 */
export function createMatcher({ verifyFmd = () => null, logger = console } = {}) {
  const warnSdkFailure = (error) => {
    logger.warn('SDK verification failed, falling back to byte comparison:', String(error).slice(0, 128));
  };

  // No log line per comparison here. An identify compares the probe with every template
  // of every enrolled member, so one line each was thousands of synchronous file writes
  // per sign-in: the sign-in and any turnstile unlock waiting behind it slowed down, and
  // the fingerprint log grew by hundreds of MB a day. The engine logs one line with the
  // decision, and POST /debug/identify-scores returns every score when calibrating.
  function matchScoreDetailed(enrolledTemplate, probeTemplate, onSdkError = warnSdkFailure) {
    const bothBase64 = !String(enrolledTemplate).includes(',') && !String(probeTemplate).includes(',');

    if (bothBase64) {
      try {
        const enrolledBuffer = Buffer.from(enrolledTemplate, 'base64');
        const probeBuffer = Buffer.from(probeTemplate, 'base64');

        if (enrolledBuffer.length > 0 && probeBuffer.length > 0) {
          const result = verifyFmd(enrolledBuffer, probeBuffer);

          if (result) {
            return {
              score: dissimilarityToScore(result.dissimilarity),
              details: {
                method: 'sdk_dpfj_compare',
                dissimilarity: result.dissimilarity,
                falsematch_rate: result.falsematch_rate,
              },
            };
          }
        }
      } catch (error) {
        onSdkError(error);
      }
    }

    return byteComparisonScore(enrolledTemplate, probeTemplate);
  }

  function matchScore(enrolledTemplate, probeTemplate) {
    return matchScoreDetailed(enrolledTemplate, probeTemplate).score;
  }

  function bestScoreForTemplates(templates, probe, onSdkError = warnSdkFailure) {
    let best = { score: 0.0, details: null };
    let bestIndex = -1;

    for (let i = 0; i < templates.length; i++) {
      const result = matchScoreDetailed(templates[i], probe, onSdkError);
      if (result.score > best.score) {
        best = result;
        bestIndex = i;
      }
    }

    return { ...best, template_index: bestIndex };
  }

  /**
   * Score every user in `users` (`{ [userId]: { templates } }`) against `probe`.
   * Returns `[{ user_id, score, template_index, details }]` sorted best first.
   */
  function scoreUsers(users, probe) {
    const scored = [];

    // A probe the SDK cannot read fails against every template. Count those and log once,
    // rather than once per enrolled template.
    let sdkFailures = 0;
    let firstSdkError = null;
    const countSdkFailure = (error) => {
      sdkFailures += 1;
      firstSdkError ??= error;
    };

    for (const [userId, record] of Object.entries(users)) {
      const templates = normalizeTemplates(record?.templates);
      if (!templates.length) {
        continue;
      }

      const result = bestScoreForTemplates(templates, probe, countSdkFailure);
      scored.push({
        user_id: Number(userId),
        score: result.score,
        template_index: result.template_index,
        details: result.details,
      });
    }

    if (sdkFailures > 0) {
      logger.warn(
        `SDK verification failed for ${sdkFailures} template(s), fell back to byte comparison:`,
        String(firstSdkError).slice(0, 128),
      );
    }

    scored.sort((a, b) => b.score - a.score);

    return scored;
  }

  return { matchScoreDetailed, matchScore, bestScoreForTemplates, scoreUsers };
}

/**
 * Decide a 1:N identification from sorted scores. The best match must clear `threshold`
 * and beat the runner-up by `margin`; otherwise it is reported as ambiguous.
 */
export function identificationDecision(scored, { threshold, margin }) {
  const best = scored[0] ?? null;
  const second = scored[1] ?? null;

  const bestUserId = best?.user_id ?? null;
  const bestScore = best?.score ?? 0.0;
  const secondBestUserId = second?.user_id ?? null;
  const secondBestScore = second?.score ?? 0.0;

  const candidateCount = scored.length;
  const passesMargin = candidateCount <= 1 || (bestScore - secondBestScore) >= margin;
  const identified = bestUserId != null && bestScore >= threshold && passesMargin;
  const ambiguous = bestUserId != null && bestScore >= threshold && !passesMargin;

  const ambiguousUserIds = ambiguous
    ? scored
      .filter((candidate) => (bestScore - candidate.score) < margin && candidate.score >= threshold)
      .slice(0, 10)
      .map((candidate) => Number(candidate.user_id))
    : [];

  return {
    bestUserId,
    bestScore,
    secondBestUserId,
    secondBestScore,
    candidateCount,
    passesMargin,
    identified,
    ambiguous,
    ambiguousUserIds,
  };
}

export function normalizeTemplates(value) {
  if (Array.isArray(value)) {
    return value.filter((item) => typeof item === 'string' && item.trim() !== '').map((item) => item.trim());
  }
  if (typeof value === 'string' && value.trim() !== '') {
    return [value.trim()];
  }

  return [];
}

/** Candidates sent by Laravel: `[{ user_id, templates | fingerprint_templates | fingerprint_template }]`. */
export function normalizeCandidates(value) {
  if (!Array.isArray(value)) {
    return [];
  }

  const candidates = [];
  for (const raw of value) {
    if (!raw || typeof raw !== 'object') {
      continue;
    }

    const userId = raw.user_id ?? raw.id;
    if (userId == null || String(userId).trim() === '' || !Number.isFinite(Number(userId))) {
      continue;
    }

    const templates = normalizeTemplates(raw.templates ?? raw.fingerprint_templates ?? raw.fingerprint_template);
    if (!templates.length) {
      continue;
    }

    candidates.push({ user_id: Number(userId), templates });
  }

  return candidates;
}

/** Turn a candidate list into the `{ [userId]: { templates } }` shape the store uses. */
export function candidatesToUsers(candidates) {
  return Object.fromEntries(candidates.map((candidate) => [String(candidate.user_id), { templates: candidate.templates }]));
}

export function enrollmentIdFor(gymId, userId) {
  return `enroll:${gymId}:${userId}`;
}
