import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import os from 'node:os';
import test from 'node:test';

import { parseCaptureTimeoutMs } from '../../kiosk-service/src/fingerprint/engine.mjs';
import { createMatcher, dissimilarityToScore } from '../../kiosk-service/src/fingerprint/matching.mjs';
import { createScanner } from '../../kiosk-service/src/fingerprint/scanner.mjs';
import { FINGERPRINT_LOG_NAME } from '../../kiosk-service/src/fingerprint/service-logs.mjs';
import { isLogFileName, logFileName } from '../../kiosk-service/src/logger.mjs';

const addonFiles = [
  '../../kiosk-service/native/dpudd_addon.cc',
];

const silent = { log() {}, info() {}, warn() {}, error() {}, debug() {} };

const observedSameFingerDissimilarities = [171, 215, 679];
const marginalSameFingerDissimilarities = [34035];
const farOneInTenThousandDissimilarity = 214748;
const defaultMatchThreshold = 0.92;
const unclearRetryMinScore = 0.25;

function readSource(relativePath) {
  return readFileSync(new URL(relativePath, import.meta.url), 'utf8');
}

// ---------------------------------------------------------------------------
// kiosk-service (live implementation, exercised directly)
// ---------------------------------------------------------------------------

test('kiosk-service SDK score calibration accepts observed same-finger dissimilarities', () => {
  for (const dissimilarity of observedSameFingerDissimilarities) {
    assert.ok(
      dissimilarityToScore(dissimilarity) >= defaultMatchThreshold,
      `dissimilarity ${dissimilarity} should stay above the default match threshold`,
    );
  }
});

test('kiosk-service SDK score calibration keeps marginal same-finger captures in the retry band', () => {
  for (const dissimilarity of marginalSameFingerDissimilarities) {
    const score = dissimilarityToScore(dissimilarity);
    assert.ok(
      score >= unclearRetryMinScore && score < defaultMatchThreshold,
      `dissimilarity ${dissimilarity} should be a retryable near miss, got ${score}`,
    );
  }

  assert.ok(dissimilarityToScore(farOneInTenThousandDissimilarity) < defaultMatchThreshold);
});

test('kiosk-service SDK score calibration rejects sentinel non-match dissimilarities', () => {
  assert.equal(dissimilarityToScore(2147483647), 0.0);
  assert.equal(dissimilarityToScore(1076291388), 0.0);
  assert.equal(dissimilarityToScore(0), 1.0);
});

test('kiosk-service matcher scores from the SDK dissimilarity, not the addon match_score', () => {
  const matcher = createMatcher({
    logger: silent,
    verifyFmd: () => ({ dissimilarity: 34035, falsematch_rate: 1, match_score: 0.999 }),
  });
  const template = Buffer.alloc(96, 7).toString('base64');

  const result = matcher.matchScoreDetailed(template, template);

  assert.equal(result.details.method, 'sdk_dpfj_compare');
  assert.equal(result.score, dissimilarityToScore(34035));
  assert.notEqual(result.score, 0.999);
});

test('kiosk-service hardware capture rejects low-quality scans before matching', async () => {
  const captures = [{ fmd: Buffer.from('low'), quality: 20 }, { fmd: Buffer.from('good'), quality: 80 }];
  const scanner = createScanner({
    env: { DPUDD_PATH: os.tmpdir(), FINGERPRINT_MIN_QUALITY: '40' },
    logger: silent,
    loadAddon: () => ({
      initialize: () => ({ devices: [{ product: 'U.are.U 4500' }] }),
      captureFmd: async () => captures.shift(),
    }),
  });

  scanner.initialize();
  assert.equal(scanner.mode, 'hardware');

  await assert.rejects(scanner.capture(1000), /Scan quality too low \(20\/100\)/);

  const capture = await scanner.capture(1000);
  assert.equal(capture.mode, 'hardware');
  assert.equal(capture.quality, 80);
  assert.equal(capture.template, Buffer.from('good').toString('base64'));
});

test('kiosk-service engine threshold defaults accept the biometric env names', () => {
  const source = readSource('../../kiosk-service/src/fingerprint/index.mjs');

  assert.match(source, /envFloat\('BIOMETRIC_MATCH_THRESHOLD', envFloat\('FINGERPRINT_ENGINE_MATCH_THRESHOLD', DEFAULT_MATCH_THRESHOLD/);
  assert.match(source, /envFloat\('BIOMETRIC_MATCH_MARGIN', envFloat\('FINGERPRINT_ENGINE_MATCH_MARGIN', DEFAULT_MATCH_MARGIN/);
  assert.match(source, /const DEFAULT_MATCH_THRESHOLD = 0\.92;/);
  assert.match(source, /const DEFAULT_MATCH_MARGIN = 0\.08;/);
});

test('kiosk-service capture timeout is bounded to 1..60 seconds', () => {
  assert.equal(parseCaptureTimeoutMs(undefined), 30000);
  assert.equal(parseCaptureTimeoutMs(0), 1000);
  assert.equal(parseCaptureTimeoutMs(999), 60000);
});

test('kiosk-service keeps the fingerprint log file name Laravel syncs', () => {
  // App\Console\Commands\SyncFingerprintServiceLogs requests fingerprint-service-YYYY-MM-DD.log.
  assert.equal(FINGERPRINT_LOG_NAME, 'fingerprint-service');
  assert.equal(logFileName(FINGERPRINT_LOG_NAME, new Date(2026, 8, 5)), 'fingerprint-service-2026-09-05.log');
  assert.equal(isLogFileName(FINGERPRINT_LOG_NAME, 'fingerprint-service-2026-09-05.log'), true);
  assert.equal(isLogFileName(FINGERPRINT_LOG_NAME, 'kiosk-service-2026-09-05.log'), false);
});

// ---------------------------------------------------------------------------
// Native addon (source checks)
// ---------------------------------------------------------------------------

test('native addon debug match score uses the same dissimilarity scale as the service', () => {
  for (const addonFile of addonFiles) {
    const source = readSource(addonFile);

    assert.match(source, /const double scale_factor = 100000\.0;/);
    assert.doesNotMatch(source, /const double scale_factor = 100\.0;/);
  }
});

test('native addon caps requested capture timeout before unsigned cast', () => {
  for (const addonFile of addonFiles) {
    const source = readSource(addonFile);

    assert.match(source, /#include <algorithm>/);
    assert.match(source, /const double capped = std::min\(t, 60000\.0\);/);
    assert.match(source, /timeout_ms = static_cast<unsigned int>\(capped\);/);
  }
});

