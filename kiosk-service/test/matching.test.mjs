import assert from 'node:assert/strict';
import test from 'node:test';

import {
  byteComparisonScore,
  candidatesToUsers,
  createMatcher,
  dissimilarityToScore,
  enrollmentIdFor,
  identificationDecision,
  normalizeCandidates,
  normalizeTemplates,
  templateToBytes,
} from '../src/fingerprint/matching.mjs';

const silent = { log() {}, warn() {} };

function csvTemplate(seed, length = 256) {
  return Array.from({ length }, (_, index) => (index * 7 + seed) % 256).join(',');
}

test('templateToBytes decodes comma separated bytes and base64, rejects garbage', () => {
  assert.deepEqual(templateToBytes('1, 2,255'), [1, 2, 255]);
  assert.deepEqual(templateToBytes(Buffer.from([9, 8, 7]).toString('base64')), [9, 8, 7]);
  assert.equal(templateToBytes('1,256'), null);
  assert.equal(templateToBytes('1,x'), null);
  assert.equal(templateToBytes(''), null);
});

test('dissimilarityToScore maps SDK dissimilarity onto 0..1 with the documented boundary', () => {
  assert.equal(dissimilarityToScore(0), 1);
  assert.equal(dissimilarityToScore(1_000_000_000), 0);
  assert.ok(dissimilarityToScore(13_000) > 0.919 && dissimilarityToScore(13_000) < 0.922);
  assert.ok(dissimilarityToScore(800_000_000) < 0.01);
});

test('byteComparisonScore scores identical templates 1 and short templates 0', () => {
  const template = csvTemplate(3);
  assert.equal(byteComparisonScore(template, template).score, 1);
  assert.equal(byteComparisonScore(template, template).details.method, 'byte_comparison');
  assert.equal(byteComparisonScore('1,2,3', '1,2,3').score, 0);
  assert.equal(byteComparisonScore(template, 'not-valid,').score, 0);
});

test('byteComparisonScore separates a near copy from a different template', () => {
  const enrolled = csvTemplate(3);
  const near = enrolled.split(',').map((value, index) => (index % 4 === 0 ? Math.min(255, Number(value) + 2) : Number(value))).join(',');
  const other = csvTemplate(90);

  assert.ok(byteComparisonScore(enrolled, near).score > 0.9);
  assert.ok(byteComparisonScore(enrolled, other).score < 0.5);
});

test('createMatcher uses the SDK for two base64 templates and falls back otherwise', () => {
  const calls = [];
  const matcher = createMatcher({
    logger: silent,
    verifyFmd: (enrolled, probe) => {
      calls.push([enrolled.length, probe.length]);
      return { dissimilarity: 0, falsematch_rate: 1, match_score: 1 };
    },
  });

  const base64 = Buffer.alloc(80, 1).toString('base64');
  const sdk = matcher.matchScoreDetailed(base64, base64);
  assert.equal(sdk.score, 1);
  assert.equal(sdk.details.method, 'sdk_dpfj_compare');
  assert.deepEqual(calls, [[80, 80]]);

  const csv = csvTemplate(1);
  const fallback = matcher.matchScoreDetailed(csv, csv);
  assert.equal(fallback.details.method, 'byte_comparison');
  assert.equal(calls.length, 1);
});

test('createMatcher falls back to byte comparison when the SDK is unavailable', () => {
  const matcher = createMatcher({ logger: silent, verifyFmd: () => null });
  const base64 = Buffer.alloc(80, 1).toString('base64');

  assert.equal(matcher.matchScoreDetailed(base64, base64).details.method, 'byte_comparison');
});

test('scoreUsers ranks users by their best template', () => {
  const matcher = createMatcher({ logger: silent });
  const probe = csvTemplate(3);
  const scored = matcher.scoreUsers({
    7: { templates: [csvTemplate(90), probe] },
    8: { templates: [csvTemplate(120)] },
    9: { templates: [] },
  }, probe);

  assert.deepEqual(scored.map((entry) => entry.user_id), [7, 8]);
  assert.equal(scored[0].score, 1);
  assert.equal(scored[0].template_index, 1);
});

test('scoreUsers writes no log line per comparison, however many templates it checks', () => {
  const lines = [];
  const logger = { log: (...args) => lines.push(['log', ...args]), warn: (...args) => lines.push(['warn', ...args]) };
  const matcher = createMatcher({ logger, verifyFmd: () => ({ dissimilarity: 500_000, falsematch_rate: 0.1, match_score: 0.1 }) });
  const probe = Buffer.alloc(80, 1).toString('base64');

  const users = {};
  for (let id = 1; id <= 200; id++) {
    users[id] = { templates: [probe, probe, probe] };
  }

  const scored = matcher.scoreUsers(users, probe);

  assert.equal(scored.length, 200);
  assert.equal(scored[0].details.method, 'sdk_dpfj_compare');
  assert.deepEqual(lines, []);
});

test('scoreUsers reports a probe the SDK cannot read once, not once per template', () => {
  const warnings = [];
  const matcher = createMatcher({
    logger: { log() {}, warn: (...args) => warnings.push(args.join(' ')) },
    verifyFmd: () => {
      throw new Error('dpfj_compare failed: bad FMD');
    },
  });
  const probe = Buffer.alloc(80, 1).toString('base64');

  const scored = matcher.scoreUsers({ 1: { templates: [probe, probe] }, 2: { templates: [probe] } }, probe);

  assert.equal(scored.length, 2);
  assert.equal(scored[0].details.method, 'byte_comparison');
  assert.equal(warnings.length, 1);
  assert.match(warnings[0], /failed for 3 template\(s\)/);
  assert.match(warnings[0], /bad FMD/);
});

test('identificationDecision applies threshold and margin', () => {
  const clear = identificationDecision([{ user_id: 7, score: 0.99 }, { user_id: 8, score: 0.4 }], { threshold: 0.92, margin: 0.08 });
  assert.equal(clear.identified, true);
  assert.equal(clear.ambiguous, false);
  assert.equal(clear.bestUserId, 7);
  assert.equal(clear.secondBestUserId, 8);

  const tooClose = identificationDecision([{ user_id: 7, score: 0.99 }, { user_id: 8, score: 0.95 }], { threshold: 0.92, margin: 0.08 });
  assert.equal(tooClose.identified, false);
  assert.equal(tooClose.ambiguous, true);
  assert.deepEqual(tooClose.ambiguousUserIds, [7, 8]);

  const weak = identificationDecision([{ user_id: 7, score: 0.5 }], { threshold: 0.92, margin: 0.08 });
  assert.equal(weak.identified, false);
  assert.equal(weak.ambiguous, false);

  const nobody = identificationDecision([], { threshold: 0.92, margin: 0.08 });
  assert.equal(nobody.identified, false);
  assert.equal(nobody.bestUserId, null);
  assert.equal(nobody.bestScore, 0);
});

test('candidate normalisation accepts the shapes Laravel sends', () => {
  const candidates = normalizeCandidates([
    { user_id: '12', templates: ['a', ' ', 'b'] },
    { id: 13, fingerprint_template: 'single' },
    { user_id: 14, templates: [] },
    { user_id: 'abc', templates: ['x'] },
    null,
  ]);

  assert.deepEqual(candidates, [
    { user_id: 12, templates: ['a', 'b'] },
    { user_id: 13, templates: ['single'] },
  ]);
  assert.deepEqual(candidatesToUsers(candidates), {
    12: { templates: ['a', 'b'] },
    13: { templates: ['single'] },
  });
  assert.deepEqual(normalizeTemplates(' one '), ['one']);
  assert.deepEqual(normalizeTemplates(42), []);
  assert.equal(enrollmentIdFor(29, 7), 'enroll:29:7');
});
