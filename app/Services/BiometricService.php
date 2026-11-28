<?php

namespace App\Services;

use App\Models\User;
use App\Models\Gym;
use App\Exceptions\BiometricException;
use App\Services\Offline\OfflineMode;
use App\Services\Offline\OfflineOutboxRecorder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class BiometricService
{
    /**
     * What the PC in the gym calls a saved finger in its queue. The gym's
     * server accepts any event type, so this needs no change on its side.
     */
    private const OFFLINE_EVENT_FINGERPRINT_SAVED = 'member.fingerprint_saved';

    /**
     * The only columns that event carries. The rest of the PC's copy of the
     * member is only as fresh as its last pull before the line went down,
     * and the server writes every column it is sent. A whole row would put
     * back a suspension, a desk hold, an erasure, a new card or an opt-out
     * the server recorded during the outage.
     */
    private const OFFLINE_FINGERPRINT_COLUMNS = [
        'uuid',
        'biometric_template',
        'has_biometric_enrolled',
        'fingerprint_id',
        'fingerprint_enrolled_at',
        'updated_at',
    ];

    protected ?string $baseUrl;
    protected ?string $apiKey;
    protected int $timeout;
    protected bool $configured = false;
    protected ?array $lastIdentificationResult = null;

    public function __construct()
    {
        $this->baseUrl = config('services.biometric.url');
        $this->apiKey = config('services.biometric.api_key');
        $this->timeout = config('services.biometric.timeout', 30);
        
        // Service is considered configured if both URL and API key are available
        $this->configured = !empty($this->baseUrl) && !empty($this->apiKey);
    }

    public function lastIdentificationResult(): ?array
    {
        return $this->lastIdentificationResult;
    }

    /**
     * Resolve biometric engine config for a gym.
     *
     * Stored per-gym in gyms.settings (multi-tenant safe):
     * - biometric.url
     * - biometric.api_key
     * - biometric.cloudflare_access_client_id (optional)
     * - biometric.cloudflare_access_client_secret (optional)
     */
    protected function resolveEngineConfig(?int $gymId): array
    {
        $gymUrl = null;
        $gymKey = null;
        $cfAccessClientId = null;
        $cfAccessClientSecret = null;

        if ($gymId && $gymId > 0) {
            $gym = Gym::query()->find($gymId);
            if ($gym) {
                $gymUrl = $gym->getSetting('biometric.url');
                $gymKey = $gym->getSetting('biometric.api_key');
                $cfAccessClientId = $gym->getSetting('biometric.cloudflare_access_client_id');
                $cfAccessClientSecret = $gym->getSetting('biometric.cloudflare_access_client_secret');
            }
        }

        // On the PC in the gym, the engine is the one next to it, at the
        // address its installer wrote into .env. The gym's settings arrive
        // from the gym's server with the address the server uses, which is
        // usually a Cloudflare tunnel back to this same PC. That address
        // needs the internet, so every finger sign-in failed during exactly
        // the outage the PC is there to cover. The Cloudflare Access pair
        // only guards the tunnel, so it is not sent either.
        if (app(OfflineMode::class)->isHub() && is_string($this->baseUrl) && trim($this->baseUrl) !== '') {
            $gymUrl = $this->baseUrl;
            $gymKey = (is_string($this->apiKey) && trim($this->apiKey) !== '') ? $this->apiKey : $gymKey;
            $cfAccessClientId = null;
            $cfAccessClientSecret = null;
        }

        $baseUrl = (is_string($gymUrl) && trim($gymUrl) !== '') ? trim($gymUrl) : $this->baseUrl;
        $apiKey = (is_string($gymKey) && trim($gymKey) !== '') ? trim($gymKey) : $this->apiKey;

        return [
            'base_url' => $baseUrl,
            'api_key' => $apiKey,
            'configured' => !empty($baseUrl) && !empty($apiKey),
            'cloudflare_access_client_id' => is_string($cfAccessClientId) && trim($cfAccessClientId) !== '' ? trim($cfAccessClientId) : null,
            'cloudflare_access_client_secret' => is_string($cfAccessClientSecret) && trim($cfAccessClientSecret) !== '' ? trim($cfAccessClientSecret) : null,
        ];
    }

    /**
     * Generate a stable local enrollment id when running without the external biometric API.
     */
    protected function makeLocalEnrollmentId(string $fingerprintData): string
    {
        return 'local:' . hash('sha256', trim($fingerprintData));
    }

    /**
     * Stable enrollment id format used by the local fingerprint engine.
     */
    protected function enrollmentIdFor(int $gymId, int $userId): string
    {
        return "enroll:{$gymId}:{$userId}";
    }

    /**
     * Choose the most representative enrollment template from multiple captures.
     *
     * The intent is to reduce per-capture variance by picking the sample that is
     * most similar to the other samples (a simple "medoid" selection).
     *
     * @param  array<int, string>  $templates
     */
    public function chooseEnrollmentTemplate(array $templates): string
    {
        $templates = array_values(array_filter(array_map('trim', $templates), fn ($t) => $t !== ''));

        if (count($templates) === 0) {
            throw BiometricException::invalidData('Fingerprint data is empty');
        }

        foreach ($templates as $template) {
            $this->validateFingerprintData($template);
        }

        if (count($templates) === 1) {
            return $templates[0];
        }

        // IMPORTANT:
        // We no longer use the naive byte-comparison matcher here, because it can
        // create confusion in logs and can mask misconfiguration.
        //
        // For enrollment, we simply pick the *largest* template (usually contains
        // more features). This keeps behavior deterministic and avoids calling
        // matchScore() in configured (SDK) mode.
        $bestIndex = 0;
        $bestLen = -1;
        foreach ($templates as $idx => $t) {
            $len = strlen($t);
            if ($len > $bestLen) {
                $bestLen = $len;
                $bestIndex = (int) $idx;
            }
        }

        Log::info('Chose fingerprint enrollment template from samples (largest payload)', [
            'sample_count' => count($templates),
            'chosen_index' => $bestIndex,
            'chosen_len' => $bestLen,
        ]);

        return $templates[$bestIndex];
    }

    /**
     * Convert a fingerprint template payload into a byte array for naive matching.
     *
     * Supports:
     * - comma-separated byte strings ("12,34,255,...")
     * - base64-encoded binary templates
     */
    protected function templateToBytes(string $template): array
    {
        $template = trim($template);

        if ($template === '') {
            return [];
        }

        if (str_contains($template, ',')) {
            $parts = array_map('trim', explode(',', $template));
            $bytes = [];
            foreach ($parts as $part) {
                if ($part === '' || !ctype_digit($part)) {
                    return [];
                }
                $byte = (int) $part;
                if ($byte < 0 || $byte > 255) {
                    return [];
                }
                $bytes[] = $byte;
            }

            return $bytes;
        }

        // Base64 templates are expected to match /^[A-Za-z0-9+/_=-]+$/ (see validateFingerprintData).
        $decoded = base64_decode($template, true);
        if ($decoded === false || $decoded === '') {
            return [];
        }

        return array_values(unpack('C*', $decoded));
    }

    /**
     * Expand a stored biometric_template into individual templates.
     *
     * Supports a JSON array payload so local/testing mode can store multiple
     * enrollment samples and match against the best one.
     *
     * @return array<int, string>
     */
    protected function storedTemplates(?string $stored): array
    {
        if ($stored === null) {
            return [];
        }

        $stored = trim($stored);
        if ($stored === '') {
            return [];
        }

        if (str_starts_with($stored, '[')) {
            $decoded = json_decode($stored, true);
            if (is_array($decoded)) {
                $templates = [];
                foreach ($decoded as $value) {
                    if (is_string($value) && trim($value) !== '') {
                        $templates[] = trim($value);
                    }
                }

                return $templates;
            }
        }

        return [$stored];
    }

    /**
     * Naive similarity score between two templates.
     *
     * NOTE: This is only intended for local/testing mode, where we need a
     * best-effort matcher without the external biometric engine.
     *
     * Score range: 0..1, higher is more similar.
     */
    protected function matchScore(string $enrolledTemplate, string $probeTemplate): float
    {
        $a = $this->templateToBytes($enrolledTemplate);
        $b = $this->templateToBytes($probeTemplate);

        if (!$a || !$b) {
            Log::debug('Matching method: BYTE_COMPARISON (invalid templates)', [
                'enrolled_len' => strlen($enrolledTemplate),
                'probe_len' => strlen($probeTemplate),
            ]);
            return 0.0;
        }

        $n = min(count($a), count($b));
        if ($n < 64) {
            Log::debug('Matching method: BYTE_COMPARISON (templates too small)', [
                'byte_count' => $n,
            ]);
            return 0.0;
        }

        // The previous average-absolute-difference score produced surprisingly
        // high matches even for unrelated templates (random bytes average to a
        // ~0.66 similarity), which can cause persistent false positives.
        //
        // Instead, score by the fraction of bytes that are within a small
        // per-byte tolerance. For random data this stays low; for templates
        // captured from the same finger (or the simulator's small-noise output)
        // it stays high.
        // Base64 templates (hardware FMD payloads) tend to vary more across
        // captures than the CSV byte templates used by the simulator.
        // Use a higher per-byte tolerance for base64 to reduce false negatives.
        // Configurable via services.biometric.base64_tolerance (default: 16)
        $isBase64 = !str_contains($enrolledTemplate, ',') && !str_contains($probeTemplate, ',');
        $tolerance = $isBase64
            ? (int) config('services.biometric.base64_tolerance', 16)
            : 8;
        $close = 0;
        for ($i = 0; $i < $n; $i++) {
            $diff = abs($a[$i] - $b[$i]);
            if ($diff <= $tolerance) {
                $close++;
            }
        }

        $score = $close / $n;

        Log::debug('Matching method: NAIVE_BYTE_COMPARISON (⚠️  NOT SDK-BASED)', [
            'format' => $isBase64 ? 'base64' : 'csv',
            'bytes_compared' => $n,
            'tolerance' => $tolerance,
            'close_bytes' => $close,
            'score' => round($score, 4),
            'WARNING' => 'Using fallback byte matching - NOT reliable for production. Configure BIOMETRIC_URL for SDK matching.',
        ]);

        return max(0.0, min(1.0, $score));
    }

    /**
     * Check if the service is properly configured
     */
    public function isAvailable(): bool
    {
        // Always available: either with external API (configured) or local fallback matcher
        return true;
    }

    /**
     * Whether this gym has a fingerprint engine to enrol against.
     * enrollFingerprint() refuses outright without one, so nothing should ask
     * a member for a finger it cannot keep.
     */
    public function isEngineConfigured(int $gymId): bool
    {
        return ($this->resolveEngineConfig($gymId)['configured'] ?? false) === true;
    }

    /**
     * Ensure service is configured before making API calls
     */
    protected function ensureConfigured(?int $gymId = null): void
    {
        $engine = $this->resolveEngineConfig($gymId);
        if (!($engine['configured'] ?? false)) {
            throw new \RuntimeException('Biometric service is not configured. Please set BIOMETRIC_URL and BIOMETRIC_API_KEY in your environment.');
        }
    }

    /**
     * Assert that all templates in an enrollment batch were captured from the same finger.
     *
     * Each template after the first is compared against template[0] using the
     * biometric engine's /verify endpoint (or the naive byte matcher when the
     * engine is not configured).  The minimum acceptable score is
     * threshold − margin (e.g. 0.92 − 0.08 = 0.84).
     *
     * Throws BiometricException::mixedFingerEnrollment() on the first failing pair.
     *
     * @param  array<int, string>  $templates
     */
    public function validateEnrollmentConsistency(array $templates, int $gymId): void
    {
        if (count($templates) < 2) {
            return;
        }

        // The engine owns the threshold and margin. They are set once in the kiosk
        // service .env, next to the SDK that produces the scores, so sending none here
        // lets the engine apply its own and report them back - the same contract
        // identifyMember() uses. The config values below are only a fallback, for an
        // engine too old to report a margin and for the naive matcher.
        $fallbackThreshold = (float) config('services.biometric.match_threshold', 0.92);
        $fallbackMargin    = (float) config('services.biometric.match_margin', 0.08);

        $reference = $templates[0];
        $engine    = $this->resolveEngineConfig($gymId);
        $useEngine = ($engine['configured'] ?? false) === true;

        foreach (array_slice($templates, 1) as $i => $probe) {
            $scanNumber = $i + 2;

            if ($useEngine) {
                try {
                    $response = $this->makeRequest('POST', '/verify', [
                        'gym_id'               => $gymId,
                        'enrolled_templates'   => [$reference],
                        'fingerprint_template' => $probe,
                    ], null, $gymId);

                    $score = (float) ($response['match_score'] ?? 0.0);

                    $engineThreshold = $response['threshold'] ?? null;
                    $engineMargin    = $response['margin'] ?? null;

                    // Only believe a sane threshold. A zero or out-of-range value would
                    // floor at 0.0 and wave every scan through. If the threshold cannot
                    // be trusted then neither can the margin beside it, so the pair is
                    // taken from one source or the other, never mixed.
                    $useEngineThreshold = is_numeric($engineThreshold)
                        && (float) $engineThreshold > 0.0
                        && (float) $engineThreshold <= 1.0;

                    if ($useEngineThreshold) {
                        $threshold     = (float) $engineThreshold;
                        $thresholdFrom = 'engine';

                        // A margin only loosens the floor, so it has to stay below the
                        // threshold it is subtracted from. Engines older than the
                        // margin-reporting change send none, and fall back here.
                        $useEngineMargin = is_numeric($engineMargin)
                            && (float) $engineMargin >= 0.0
                            && (float) $engineMargin < $threshold;

                        $margin     = $useEngineMargin ? (float) $engineMargin : $fallbackMargin;
                        $marginFrom = $useEngineMargin ? 'engine' : 'config';
                    } else {
                        $threshold     = $fallbackThreshold;
                        $margin        = $fallbackMargin;
                        $thresholdFrom = 'config';
                        $marginFrom    = 'config';
                    }
                } catch (\Throwable $e) {
                    Log::warning('validateEnrollmentConsistency: engine call failed; blocking enrollment', [
                        'scan_number' => $scanNumber,
                        'error'       => $e->getMessage(),
                    ]);

                    if ($e instanceof BiometricException) {
                        throw $e;
                    }

                    throw BiometricException::apiError(
                        'Unable to verify fingerprint scans are from the same finger. Ensure the fingerprint engine is running on the kiosk.',
                        503
                    );
                }
            } else {
                $score         = $this->matchScore($reference, $probe);
                $threshold     = $fallbackThreshold;
                $margin        = $fallbackMargin;
                $thresholdFrom = 'config';
                $marginFrom    = 'config';
            }

            $floor = max(0.0, $threshold - $margin);

            Log::info('Enrollment consistency check', [
                'scan_number'     => $scanNumber,
                'score'           => round($score, 4),
                'floor'           => $floor,
                'threshold'       => $threshold,
                'margin'          => $margin,
                'threshold_from'  => $thresholdFrom,
                'margin_from'     => $marginFrom,
                'passed'          => $score >= $floor,
                'method'          => $useEngine ? 'engine' : 'naive_byte',
            ]);

            if ($score < $floor) {
                throw BiometricException::mixedFingerEnrollment($scanNumber, $score, $floor);
            }
        }
    }

    /**
     * Enroll new fingerprint(s) for a user.
     *
     * @param  User  $user
     * @param  string|array<int, string>  $fingerprintData  Single template or array of templates
     */
    public function enrollFingerprint(User $user, string|array $fingerprintData): array
    {
        // Normalize input to array
        $templates = is_array($fingerprintData) ? $fingerprintData : [$fingerprintData];
        $templates = array_values(array_filter(array_map('trim', $templates), fn ($t) => $t !== ''));

        if (empty($templates)) {
            throw BiometricException::invalidData('No fingerprint data provided');
        }

        foreach ($templates as $template) {
            $this->validateFingerprintData($template);
        }

        $gymId = is_numeric($user->gym_id) ? (int) $user->gym_id : null;
        if (!$gymId) {
            throw BiometricException::invalidData('Cannot enroll fingerprint: user has no gym_id');
        }

        $engine = $this->resolveEngineConfig($gymId);

        // No fallbacks: enrollment requires the external biometric engine to be configured.
        if (($engine['configured'] ?? false) !== true) {
            throw BiometricException::apiError('Biometric engine is not configured. Set BIOMETRIC_URL and BIOMETRIC_API_KEY (or per-gym biometric.url / biometric.api_key).', 503);
        }

        // Guardrail: all templates must be from the same finger.
        $this->validateEnrollmentConsistency($templates, $gymId);

        // Guardrail: prevent the same finger being enrolled to multiple users.
        // This avoids ambiguous identification at check-in time.
        $otherUsers = User::where('gym_id', $gymId)
            ->where('role', 'member')
            ->whereKeyNot($user->id)
            ->whereNotNull('biometric_template')
            ->get(['id', 'biometric_template']);

        $runExactDuplicateCheck = function () use ($gymId, $user, $templates, $otherUsers): void {
            $existingHashes = [];
            $existingUsersByHash = [];
            foreach ($otherUsers as $candidate) {
                $candidateTemplates = $this->storedTemplates($candidate->biometric_template);
                foreach ($candidateTemplates as $t) {
                    $h = hash('sha256', trim($t));
                    $existingHashes[$h] = true;
                    $existingUsersByHash[$h] = array_values(array_unique(array_merge($existingUsersByHash[$h] ?? [], [(int) $candidate->id])));
                }
            }

            foreach ($templates as $t) {
                $h = hash('sha256', trim($t));
                if (isset($existingHashes[$h])) {
                    Log::warning('Duplicate fingerprint enrollment blocked (exact match)', [
                        'gym_id' => $gymId,
                        'enrolling_user_id' => $user->id,
                        'matched_user_ids' => $existingUsersByHash[$h] ?? [],
                    ]);
                    throw BiometricException::duplicateEnrollment();
                }
            }
        };

        if ($otherUsers->isNotEmpty()) {
            if (($engine['configured'] ?? false) === true) {
                try {
                    $candidates = [];
                    foreach ($otherUsers as $candidate) {
                        $candidateTemplates = $this->storedTemplates($candidate->biometric_template);
                        if (empty($candidateTemplates)) {
                            continue;
                        }
                        $candidates[] = [
                            'user_id' => (int) $candidate->id,
                            'templates' => $candidateTemplates,
                        ];
                    }

                    if (!empty($candidates)) {
                        $duplicateThreshold = max(0.95, (float) config('services.biometric.match_threshold', 0.92));
                        $duplicateMargin = (float) config('services.biometric.match_margin', 0.08);

                        $matchedUserIds = [];
                        foreach (array_slice($templates, 0, 3) as $probeTemplate) {
                            $resp = $this->makeRequest('POST', '/identify', [
                                'gym_id' => $gymId,
                                'fingerprint_template' => $probeTemplate,
                                'threshold' => $duplicateThreshold,
                                'margin' => $duplicateMargin,
                                'candidates' => $candidates,
                            ], null, $gymId);

                            if (($resp['identified'] ?? false) === true && isset($resp['user_id']) && is_numeric($resp['user_id'])) {
                                $matchedUserIds[] = (int) $resp['user_id'];
                            }

                            if (($resp['ambiguous'] ?? false) === true) {
                                if (isset($resp['best_user_id']) && is_numeric($resp['best_user_id'])) {
                                    $matchedUserIds[] = (int) $resp['best_user_id'];
                                }
                                if (isset($resp['ambiguous_user_ids']) && is_array($resp['ambiguous_user_ids'])) {
                                    foreach ($resp['ambiguous_user_ids'] as $v) {
                                        if (is_numeric($v)) {
                                            $matchedUserIds[] = (int) $v;
                                        }
                                    }
                                }
                            }
                        }

                        $matchedUserIds = array_values(array_unique(array_filter($matchedUserIds, fn ($v) => is_int($v) && $v > 0)));
                        if (!empty($matchedUserIds)) {
                            $matchedUsers = User::whereIn('id', $matchedUserIds)
                                ->where('gym_id', $gymId)
                                ->get(['id', 'first_name', 'last_name', 'email']);

                            Log::warning('Duplicate fingerprint enrollment blocked (SDK matching)', [
                                'gym_id' => $gymId,
                                'enrolling_user_id' => $user->id,
                                'matched_user_ids' => $matchedUserIds,
                                'matched_users' => $matchedUsers->map(fn ($u) => [
                                    'id' => (int) $u->id,
                                    'name' => trim("{$u->first_name} {$u->last_name}"),
                                    'email' => $u->email,
                                ])->all(),
                                'threshold' => $duplicateThreshold,
                                'margin' => $duplicateMargin,
                            ]);

                            throw BiometricException::duplicateEnrollment();
                        }
                    }
                } catch (\Throwable $e) {
                    if ($e instanceof BiometricException) {
                        throw $e;
                    }

                    if (app()->environment('testing')) {
                        // Unit/feature tests run without the fingerprint engine.
                        // Fall back to an exact-template duplicate check so tests remain deterministic.
                        Log::debug('Fingerprint engine unreachable during duplicate check; using exact-match fallback (testing).', [
                            'gym_id' => $gymId,
                            'enrolling_user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ]);
                        $runExactDuplicateCheck();
                    } else {
                        throw BiometricException::apiError(
                            'Unable to verify fingerprint uniqueness. Ensure the fingerprint engine is running on the kiosk.',
                            503
                        );
                    }
                }
            } else {
                $runExactDuplicateCheck();
            }
        }

        // Store templates ONLY in MySQL (users.biometric_template). The local Node
        // fingerprint engine is treated as stateless: it receives templates from
        // Laravel at match-time.
        $enrollmentId = $this->enrollmentIdFor($gymId, (int) $user->id);
        $storedTemplates = count($templates) > 1 ? json_encode($templates) : $templates[0];

        // The save and the note for the gym's server go together. On the PC
        // a save whose note failed would never reach the server.
        DB::transaction(function () use ($user, $enrollmentId, $storedTemplates): void {
            $user->update([
                'fingerprint_id' => $enrollmentId,
                'fingerprint_enrolled_at' => now(),
                'has_biometric_enrolled' => true,
                'biometric_template' => $storedTemplates,
            ]);

            $this->queueEnrolmentForCloud($user);
        });

        Log::info('Fingerprint enrolled (stored in DB)', [
            'user_id' => $user->id,
            'gym_id' => $gymId,
            'enrollment_id' => $enrollmentId,
            'template_count' => count($templates),
        ]);

        return [
            'success' => true,
            'enrollment_id' => $enrollmentId,
            'quality_score' => null,
            'template_count' => count($templates),
        ];
    }

    /**
     * Send a finger saved on the PC in the gym up to the gym's server.
     *
     * Only the PC does anything here, for any finger saved on it: at a kiosk
     * registration, or when the kiosk offers setup after a sign-in. A kiosk
     * registration on the PC sends the new member before their finger is
     * saved, and nothing sent it again afterwards, so the server had the
     * scans but no fingerprint_id. Finger sign-in there only looks at members
     * with one, so the member was never recognised by finger once the kiosks
     * were back on the server.
     *
     * Only the finger goes (OFFLINE_FINGERPRINT_COLUMNS), so the server
     * changes just those columns on a member it already has. On the member's
     * stream, so it lands after their registration.
     */
    protected function queueEnrolmentForCloud(User $user): void
    {
        if (! app(OfflineMode::class)->isHub()) {
            return;
        }

        $recorder = app(OfflineOutboxRecorder::class);

        $op = $recorder->upsert($user);
        $op['row'] = array_intersect_key(
            (array) ($op['row'] ?? []),
            array_flip(self::OFFLINE_FINGERPRINT_COLUMNS),
        );

        $recorder->record(
            self::OFFLINE_EVENT_FINGERPRINT_SAVED,
            [$op],
            $recorder->streamForMember($user->uuid),
            now(),
        );
    }

    /**
     * Verify a fingerprint against a specific user
     */
    public function verifyFingerprint(User $user, string $fingerprintData): bool
    {
        if (!$user->fingerprint_id) {
            throw BiometricException::notEnrolled();
        }

        $this->validateFingerprintData($fingerprintData);

        $gymId = is_numeric($user->gym_id) ? (int) $user->gym_id : null;
        $engine = $this->resolveEngineConfig($gymId);

        // Outside of automated tests, do not allow falling back to the naive byte
        // matcher. If the engine isn't configured, treat this as a hard outage.
        if (($engine['configured'] ?? false) !== true) {
            throw BiometricException::apiError('Biometric engine is not configured. Set BIOMETRIC_URL and BIOMETRIC_API_KEY (or per-gym biometric.url / biometric.api_key).', 503);
        }

        try {
            $enrolledTemplates = $this->storedTemplates($user->biometric_template);
            if (empty($enrolledTemplates)) {
                Log::warning('Fingerprint verification skipped: missing stored templates', [
                    'user_id' => $user->id,
                    'gym_id' => $user->gym_id,
                    'has_fingerprint_id' => (bool) $user->fingerprint_id,
                ]);
                return false;
            }
            $response = $this->makeRequest('POST', '/verify', [
                'enrollment_id' => $user->fingerprint_id,
                'fingerprint_template' => $fingerprintData,
                'gym_id' => $user->gym_id,
                'enrolled_templates' => $enrolledTemplates,
            ], null, $gymId);

            $verified = $response['verified'] ?? false;
            $score = $response['match_score'] ?? 0;

            Log::info('Fingerprint verification attempt', [
                'user_id' => $user->id,
                'verified' => $verified,
                'match_score' => $score,
            ]);

            return $verified;

        } catch (\Exception $e) {
            Log::error('Fingerprint verification failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Identify a member from fingerprint (1:N matching)
     */
    public function identifyMember(int $gymId, string $fingerprintData): ?User
    {
        $this->lastIdentificationResult = null;
        $this->validateFingerprintData($fingerprintData);

        $engine = $this->resolveEngineConfig($gymId);
        $configured = (bool) ($engine['configured'] ?? false);

        Log::debug('Identification path decision', [
            'configured' => $configured,
            'environment' => app()->environment(),
            'will_use_local' => !$configured,
            'base_url' => $engine['base_url'] ?? null,
            'has_api_key' => !empty($engine['api_key'] ?? null),
        ]);
        
        if (!$configured) {
            // Production/local runtime: do NOT fall back.
            throw BiometricException::apiError('Biometric engine is not configured. Set BIOMETRIC_URL and BIOMETRIC_API_KEY (or per-gym biometric.url / biometric.api_key).', 503);
        }

        try {
            // NOTE: Log the effective per-gym base URL (resolveEngineConfig can override the global env).
            Log::info('Using SDK-BASED matching via external API', [
                'gym_id' => $gymId,
                'api_url' => $engine['base_url'] ?? $this->baseUrl,
                'method' => 'DigitalPersona dpfj_compare or equivalent',
            ]);

            // The engine runs locally next to the scanner hardware. Persisted templates live
            // in MySQL (users.biometric_template), so we pass candidates explicitly.
            $rawCandidates = User::where('gym_id', $gymId)
                ->where('role', 'member')
                ->where('is_active', true)
                ->whereNotNull('fingerprint_id')
                ->whereNotNull('biometric_template')
                ->get(['id', 'gym_id', 'biometric_template']);

            $candidates = [];
            foreach ($rawCandidates as $candidate) {
                $templates = $this->storedTemplates($candidate->biometric_template);
                if (empty($templates)) {
                    continue;
                }
                $candidates[] = [
                    'user_id' => (int) $candidate->id,
                    'templates' => $templates,
                ];
            }

            Log::debug('Fingerprint identification candidates (engine mode)', [
                'gym_id' => $gymId,
                'candidate_count' => count($candidates),
            ]);

            $response = $this->makeRequest('POST', '/identify', [
                'gym_id' => $gymId,
                'fingerprint_template' => $fingerprintData,
                'candidates' => $candidates,
            ], null, $gymId);

            $identified = (bool) ($response['identified'] ?? false);
            $bestUserId = $response['best_user_id'] ?? null;
            $matchScore = $response['match_score'] ?? null;
            $secondBestScore = $response['second_best_score'] ?? null;
            $threshold = $response['threshold'] ?? config('services.biometric.match_threshold', 0.92);
            $margin = $response['margin'] ?? config('services.biometric.match_margin', 0.08);
            $unclearRetryMinScore = (float) config('services.biometric.unclear_retry_min_score', 0.25);

            $passesThreshold = is_numeric($matchScore)
                ? ((float) $matchScore >= (float) $threshold)
                : null;

            $passesMargin = (is_numeric($matchScore) && is_numeric($secondBestScore))
                ? (((float) $matchScore - (float) $secondBestScore) >= (float) $margin)
                : null;

            $failureReason = null;
            if (!$identified) {
                if ($passesThreshold === false) {
                    $failureReason = 'below_threshold';
                } elseif ($passesMargin === false) {
                    $failureReason = 'margin_failed';
                } elseif (!isset($response['user_id'])) {
                    $failureReason = 'missing_user_id';
                } else {
                    $failureReason = 'unknown';
                }
            }

            $retryableUnclear = $failureReason === 'below_threshold'
                && is_numeric($matchScore)
                && (float) $matchScore >= $unclearRetryMinScore
                && (float) $matchScore < (float) $threshold;

            $this->lastIdentificationResult = [
                'identified' => $identified,
                'best_user_id' => is_numeric($bestUserId) ? (int) $bestUserId : null,
                'match_score' => is_numeric($matchScore) ? (float) $matchScore : null,
                'second_best_score' => is_numeric($secondBestScore) ? (float) $secondBestScore : null,
                'threshold' => is_numeric($threshold) ? (float) $threshold : null,
                'margin' => is_numeric($margin) ? (float) $margin : null,
                'failure_reason' => $failureReason,
                'fingerprint_retryable' => $retryableUnclear,
            ];

            $ambiguousUserIds = [];
            if (isset($response['ambiguous_user_ids']) && is_array($response['ambiguous_user_ids'])) {
                $ambiguousUserIds = array_values(array_unique(array_filter(array_map(function ($v) {
                    return is_numeric($v) ? (int) $v : null;
                }, $response['ambiguous_user_ids']), fn ($v) => is_int($v) && $v > 0)));
            }

            $ambiguous = (bool) ($response['ambiguous'] ?? false)
                || ($failureReason === 'margin_failed' && !empty($ambiguousUserIds));

            if ($ambiguous) {
                $members = !empty($ambiguousUserIds)
                    ? User::whereIn('id', $ambiguousUserIds)
                        ->where('gym_id', $gymId)
                        ->get(['id', 'first_name', 'last_name', 'email'])
                    : collect();

                Log::warning('Fingerprint match ambiguous (SDK matching)', [
                    'gym_id' => $gymId,
                    'matching_method' => 'SDK_BASED',
                    'best_user_id' => $bestUserId,
                    'match_score' => $matchScore,
                    'second_best_score' => $secondBestScore,
                    'threshold' => $threshold,
                    'margin' => $margin,
                    'ambiguous_user_ids' => $ambiguousUserIds,
                    'ambiguous_users' => $members->map(fn ($u) => [
                        'id' => (int) $u->id,
                        'name' => trim("{$u->first_name} {$u->last_name}"),
                        'email' => $u->email,
                    ])->all(),
                ]);

                throw BiometricException::ambiguousMatch();
            }

            if (!$identified || !isset($response['user_id'])) {
                Log::info('Fingerprint not identified (SDK matching)', [
                    'gym_id' => $gymId,
                    'matching_method' => 'SDK_BASED',
                    'identified' => $identified,
                    'best_user_id' => $bestUserId,
                    'match_score' => $matchScore,
                    'second_best_score' => $secondBestScore,
                    'threshold' => $threshold,
                    'margin' => $margin,
                    'passes_threshold' => $passesThreshold,
                    'passes_margin' => $passesMargin,
                    'failure_reason' => $failureReason,
                ]);
                return null;
            }

            $user = User::where('id', $response['user_id'])
                ->where('gym_id', $gymId)
                ->where('is_active', true)
                ->first();

            if (!$user) {
                Log::warning('Fingerprint engine identified user_id but no active user found in gym', [
                    'gym_id' => $gymId,
                    'engine_user_id' => $response['user_id'] ?? null,
                    'engine_best_user_id' => $response['best_user_id'] ?? null,
                    'match_score' => $response['match_score'] ?? null,
                    'second_best_score' => $response['second_best_score'] ?? null,
                ]);

                return null;
            }

            if ($user) {
                Log::info('Member identified by fingerprint (SDK matching)', [
                    'user_id' => $user->id,
                    'gym_id' => $gymId,
                    'matching_method' => 'SDK_BASED',
                    'match_score' => $response['match_score'] ?? null,
                ]);
            }

            return $user;

        } catch (BiometricException $e) {
            // Important: allow certain errors to bubble so the kiosk can surface actionable messages.
            // - 409: ambiguous match
            // - 503: biometric engine/fingerprint service offline/unreachable
            $code = (int) $e->getCode();
            if ($code === 409 || $code >= 500) {
                throw $e;
            }

            Log::error('Fingerprint identification failed (SDK matching)', [
                'gym_id' => $gymId,
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
            ]);

            return null;
        } catch (\Throwable $e) {
            Log::error('Fingerprint identification failed (SDK matching)', [
                'gym_id' => $gymId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Delete fingerprint enrollment
     */
    public function deleteEnrollment(User $user): bool
    {
        if (!$user->fingerprint_id && !$user->biometric_template) {
            return true;
        }

        // Templates are stored in MySQL, not on the engine.
        $user->update([
            'biometric_template' => null,
            'fingerprint_id' => null,
            'fingerprint_enrolled_at' => null,
            'has_biometric_enrolled' => false,
        ]);

        Log::info('Fingerprint enrollment deleted (DB)', [
            'user_id' => $user->id,
        ]);

        return true;
    }

    /**
     * Update fingerprint template(s)
     * 
     * @param  User  $user
     * @param  string|array<int, string>  $fingerprintData
     */
    public function updateFingerprint(User $user, string|array $fingerprintData): array
    {
        // Delete existing enrollment first
        $this->deleteEnrollment($user);

        // Re-enroll with new template(s)
        return $this->enrollFingerprint($user, $fingerprintData);
    }

    /**
     * Ask the engine whether it is up, and time the round trip.
     *
     * Settings → Access needs the answer as it stands now rather than the
     * five-minute cached one checkScannerHealth() serves, and it needs to know
     * *why* an engine is quiet: never configured, or configured and silent.
     *
     * @return array{
     *     configured: bool,
     *     host: string|null,
     *     reachable: bool,
     *     response_ms: int|null,
     *     scanner_connected: bool|null,
     *     sdk_version: string|null,
     *     message: string,
     *     checked_at: string
     * }
     */
    public function probeEngine(int $gymId, int $timeout = 6): array
    {
        $engine = $this->resolveEngineConfig($gymId);
        $baseUrl = trim((string) ($engine['base_url'] ?? ''));

        $result = [
            'configured' => (bool) ($engine['configured'] ?? false),
            'host' => $baseUrl !== '' ? (parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl) : null,
            'reachable' => false,
            'response_ms' => null,
            'scanner_connected' => null,
            'sdk_version' => null,
            'message' => 'No fingerprint engine is configured for this gym.',
            'checked_at' => now()->toIso8601String(),
        ];

        if (! $result['configured']) {
            return $result;
        }

        $headers = [
            'Authorization' => 'Bearer '.$engine['api_key'],
            'Accept' => 'application/json',
        ];

        if (! empty($engine['cloudflare_access_client_id']) && ! empty($engine['cloudflare_access_client_secret'])) {
            $headers['CF-Access-Client-Id'] = $engine['cloudflare_access_client_id'];
            $headers['CF-Access-Client-Secret'] = $engine['cloudflare_access_client_secret'];
        }

        $startedAt = microtime(true);

        try {
            $response = Http::baseUrl($baseUrl)
                ->timeout($timeout)
                ->withHeaders($headers)
                ->get('/health', ['gym_id' => $gymId]);
        } catch (\Throwable $e) {
            Log::warning('Fingerprint engine probe failed', [
                'gym_id' => $gymId,
                'base_url' => $baseUrl,
                'error' => $e->getMessage(),
            ]);

            $result['message'] = 'The engine did not answer. Check that it is running and reachable from this server.';

            return $result;
        }

        $result['response_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

        if (! $response->successful()) {
            $result['message'] = $response->status() === 401
                ? 'The engine refused the saved API key.'
                : sprintf('The engine answered with HTTP %d.', $response->status());

            return $result;
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : [];

        $result['reachable'] = true;
        $result['scanner_connected'] = array_key_exists('scanner_connected', $payload)
            ? (bool) $payload['scanner_connected']
            : null;
        $result['sdk_version'] = isset($payload['sdk_version']) ? (string) $payload['sdk_version'] : null;
        $result['message'] = $result['scanner_connected'] === false
            ? 'The engine is up but reports no scanner attached.'
            : 'The engine answered.';

        return $result;
    }

    /**
     * Check scanner health/connectivity
     */
    public function checkScannerHealth(int $gymId): array
    {
        $cacheKey = "biometric_health_{$gymId}";

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($gymId) {
            try {
                $response = $this->makeRequest('GET', '/health', [
                    'gym_id' => $gymId,
                ], null, $gymId);

                return [
                    'healthy' => $response['status'] === 'ok',
                    'scanner_connected' => $response['scanner_connected'] ?? false,
                    'sdk_version' => $response['sdk_version'] ?? 'unknown',
                    'last_check' => now()->toIso8601String(),
                    'error' => null,
                ];

            } catch (\Exception $e) {
                return [
                    'healthy' => false,
                    'scanner_connected' => false,
                    'sdk_version' => 'unknown',
                    'last_check' => now()->toIso8601String(),
                    'error' => $e->getMessage(),
                ];
            }
        });
    }

    /**
     * Get enrollment statistics for a gym
     */
    public function getEnrollmentStats(int $gymId): array
    {
        $totalMembers = User::where('gym_id', $gymId)
            ->where('role', 'member')
            ->where('is_active', true)
            ->count();

        $enrolledMembers = User::where('gym_id', $gymId)
            ->where('role', 'member')
            ->where('is_active', true)
            ->whereNotNull('fingerprint_id')
            ->count();

        return [
            'total_members' => $totalMembers,
            'enrolled_members' => $enrolledMembers,
            'enrollment_rate' => $totalMembers > 0 
                ? round(($enrolledMembers / $totalMembers) * 100, 1)
                : 0,
            'not_enrolled' => $totalMembers - $enrolledMembers,
        ];
    }

    /**
     * Get members needing enrollment
     */
    public function getMembersNeedingEnrollment(int $gymId, int $limit = 50): \Illuminate\Support\Collection
    {
        return User::where('gym_id', $gymId)
            ->where('role', 'member')
            ->where('is_active', true)
            ->whereNull('fingerprint_id')
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get(['id', 'name', 'email', 'created_at']);
    }

    /**
     * Ask the fingerprint engine to remove enrollments for user IDs that no longer exist
     * (or are soft-deleted) in the Laravel database.
     *
     * The engine keeps only the provided user IDs for this gym.
     */
    public function cleanupOrphanedEnrollments(int $gymId, array $keepUserIds): array
    {
        $keepUserIds = array_values(array_unique(array_filter(array_map(function ($v) {
            return is_numeric($v) ? (int) $v : null;
        }, $keepUserIds), fn ($v) => is_int($v) && $v > 0)));

        // Previously this cleaned `enrollments.json` on the kiosk.
        // Now templates are stored in MySQL, so "cleanup" means clearing biometric
        // data for users that should no longer exist/be considered enrolled.

        // The users to clear are mostly soft-deleted rows, which the default
        // query hides, so look at them too.
        $query = User::withTrashed()
            ->where('gym_id', $gymId)
            ->whereNotNull('fingerprint_id');

        if (!empty($keepUserIds)) {
            $query->whereNotIn('id', $keepUserIds);
        }

        $toClear = $query->pluck('id')->all();

        $cleared = 0;
        if (!empty($toClear)) {
            $cleared = User::withTrashed()
                ->where('gym_id', $gymId)
                ->whereIn('id', $toClear)
                ->update([
                    'biometric_template' => null,
                    'fingerprint_id' => null,
                    'fingerprint_enrolled_at' => null,
                    'has_biometric_enrolled' => false,
                ]);
        }

        return [
            'success' => true,
            'gym_id' => $gymId,
            'cleared_count' => $cleared,
            'remaining_count' => User::where('gym_id', $gymId)->whereNotNull('fingerprint_id')->count(),
            'cleared_user_ids' => array_slice($toClear, 0, 100),
            'cleared_user_ids_truncated' => count($toClear) > 100,
        ];
    }

    /**
     * Ask the fingerprint engine to reset enrollments for this gym back to an empty state.
     *
     * This is destructive: existing members will need to re-enroll fingerprints.
     */
    public function resetEnrollments(int $gymId): array
    {
        // Soft-deleted users are included so none of them keeps a template.
        $cleared = User::withTrashed()
            ->where('gym_id', $gymId)
            ->whereNotNull('fingerprint_id')
            ->update([
                'biometric_template' => null,
                'fingerprint_id' => null,
                'fingerprint_enrolled_at' => null,
                'has_biometric_enrolled' => false,
            ]);

        return [
            'success' => true,
            'gym_id' => $gymId,
            'cleared_count' => $cleared,
        ];
    }

    /**
     * Capture fingerprint from scanner (for kiosk)
     */
    public function captureFingerprint(int $gymId, int $timeoutSeconds = 30): array
    {
        try {
            $response = $this->makeRequest('POST', '/capture', [
                'gym_id' => $gymId,
                'timeout' => $timeoutSeconds,
            ], $timeoutSeconds + 5, $gymId);

            if ($response['success']) {
                return [
                    'success' => true,
                    'template' => $response['template'],
                    'quality_score' => $response['quality_score'] ?? null,
                    'image_base64' => $response['image'] ?? null,
                ];
            }

            return [
                'success' => false,
                'error' => $response['error'] ?? 'Capture failed',
            ];

        } catch (\Exception $e) {
            Log::error('Fingerprint capture failed', [
                'gym_id' => $gymId,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Validate fingerprint quality
     */
    public function validateQuality(string $fingerprintData): array
    {
        try {
            $response = $this->makeRequest('POST', '/validate-quality', [
                'fingerprint_template' => $fingerprintData,
            ]);

            return [
                'valid' => $response['valid'] ?? false,
                'quality_score' => $response['quality_score'] ?? 0,
                'issues' => $response['issues'] ?? [],
            ];

        } catch (\Exception $e) {
            return [
                'valid' => false,
                'quality_score' => 0,
                'issues' => ['Unable to validate: ' . $e->getMessage()],
            ];
        }
    }

    // Private methods

    protected function validateFingerprintData(string $data): void
    {
        $data = trim($data);

        if ($data === '') {
            throw BiometricException::invalidData('Fingerprint data is empty');
        }

        // Accept either base64-encoded templates or raw templates (for example,
        // the comma-separated byte strings produced by the local kiosk service
        // WebSocket). We only enforce a minimum length to reject obviously bogus
        // payloads and rely on the downstream biometric engine for strict checks.
        if (str_contains($data, ',')) {
            $parts = explode(',', $data);
            $count = count($parts);
            if ($count < 100 || $count > 10000) {
                throw BiometricException::invalidData('Fingerprint data has an invalid size');
            }

            $uniqueValues = [];
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '' || !ctype_digit($part)) {
                    throw BiometricException::invalidData('Fingerprint data contains invalid bytes');
                }
                $byte = (int) $part;
                if ($byte < 0 || $byte > 255) {
                    throw BiometricException::invalidData('Fingerprint data contains out-of-range bytes');
                }
                $uniqueValues[$byte] = true;
            }

            if (count($uniqueValues) < 4) {
                throw BiometricException::invalidData('Fingerprint data looks invalid');
            }

            return;
        }

        if (strlen($data) < 100) {
            throw BiometricException::invalidData('Fingerprint data too small');
        }

        if (!preg_match('/^[A-Za-z0-9+\/_=-]+$/', $data)) {
            throw BiometricException::invalidData('Fingerprint data format is invalid');
        }
    }

    protected function makeRequest(string $method, string $endpoint, array $data = [], ?int $timeout = null, ?int $gymId = null): array
    {
        $this->ensureConfigured($gymId);
        
        $timeout = $timeout ?? $this->timeout;

        $engine = $this->resolveEngineConfig($gymId);
        $baseUrl = $engine['base_url'] ?? null;
        $apiKey = $engine['api_key'] ?? null;

        $headers = [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if (!empty($engine['cloudflare_access_client_id']) && !empty($engine['cloudflare_access_client_secret'])) {
            $headers['CF-Access-Client-Id'] = $engine['cloudflare_access_client_id'];
            $headers['CF-Access-Client-Secret'] = $engine['cloudflare_access_client_secret'];
        }

        $http = Http::baseUrl($baseUrl)
            ->timeout($timeout)
            ->withHeaders($headers);

        try {
            $response = match(strtoupper($method)) {
                'GET' => $http->get($endpoint, $data),
                'POST' => $http->post($endpoint, $data),
                'PUT' => $http->put($endpoint, $data),
                'DELETE' => $http->delete($endpoint),
                default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}"),
            };
        } catch (ConnectionException $e) {
            Log::warning('Biometric engine connection failed', [
                'gym_id' => $gymId,
                'endpoint' => $endpoint,
                'base_url' => $baseUrl,
                'error' => $e->getMessage(),
            ]);

            throw BiometricException::apiError(
                'Fingerprint service is unreachable. Ensure the fingerprint service is running and the BIOMETRIC_URL is correct.',
                503
            );
        }

        $status = $response->status();
        $payload = $response->json();
        $contentType = strtolower((string) $response->header('Content-Type'));
        $isHtml = str_contains($contentType, 'text/html');

        if (!$response->successful()) {
            if (!is_array($payload)) {
                $message = match ($status) {
                    401 => 'Biometric engine request was unauthorized. Check the Biometric API Key (must match FINGERPRINT_ENGINE_API_KEY on the kiosk).',
                    403 => 'Biometric engine request was blocked (403). If Cloudflare Access is enabled, ensure the gym has Cloudflare Access Client ID/Secret configured (CF-Access-Client-Id/Secret).',
                    default => 'Biometric engine request failed with a non-JSON response.',
                };

                throw BiometricException::apiError($message, $status);
            }

            throw BiometricException::apiError(
                $payload['error'] ?? $payload['message'] ?? 'API request failed',
                $status
            );
        }

        if (!is_array($payload)) {
            $message = $isHtml
                ? 'Biometric engine returned HTML instead of JSON (likely Cloudflare Access login page). Ensure CF-Access-Client-Id/Secret are configured for this gym and the Access application allows Service Auth.'
                : 'Biometric engine returned an unexpected non-JSON response.';

            throw BiometricException::apiError($message, $status);
        }

        return $payload;
    }

    /**
     * Mock identification for testing/development
     */
    public function mockIdentify(int $gymId, string $testUserId): ?User
    {
        if (!app()->environment('local', 'testing')) {
            throw new \RuntimeException('Mock identification only available in testing');
        }

        return User::where('gym_id', $gymId)
            ->where('id', $testUserId)
            ->first();
    }
}
