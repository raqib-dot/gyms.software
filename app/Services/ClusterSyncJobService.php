<?php

namespace App\Services;

use App\Models\ClusterSyncJob;
use App\Models\ServerNode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ClusterSyncJobService
{
    /**
     * Set on a job saved with its passwords and secrets taken out (the
     * caller's auditPayload). Such a job is only a record: sending it would
     * set an owner's password, or a node's partner secrets, to the literal
     * text "[REDACTED]".
     */
    public const REDACTED_COPY_MARKER = '_redacted_copy';

    private const REDACTED_VALUE = '[REDACTED]';

    /**
     * The jobs whose callers pass an auditPayload, so the only ones that can
     * have been saved as a copy with the passwords and secrets taken out.
     * Only these are checked for the redaction text itself: in any other
     * job (a ticket reply, an inbound email) that text is just content.
     */
    private const REDACTED_COPY_EVENT_PREFIXES = [
        'gym_owner_action_',
        'platform_gocardless_',
    ];

    private const REDACTED_COPY_EVENTS = [
        'platform_stripe_connect_settings_sync',
        'platform_mailcast_settings_sync',
    ];

    /** How many times a queued job is tried before it is marked failed. */
    public const DEFAULT_MAX_ATTEMPTS = 25;

    /**
     * Jobs that carry the whole current state of one thing, grouped by that
     * thing, with the payload fields that name it. Once a newer job for the
     * same thing and target has been delivered, an older one still waiting
     * in the queue is out of date: sending it late would undo the newer one
     * (block an IP the admin has just unblocked, or put back an owner's old
     * marketing choice). Events that each matter on their own (Stripe events,
     * support ticket replies, inbound mail) are not listed and are always sent.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const REPLACEABLE_EVENTS = [
        'user_directory_upsert' => ['user-directory', ['user_uuid']],
        'user_directory_delete' => ['user-directory', ['user_uuid']],
        'gym_directory_sync' => ['gym-directory', ['gym_uuid']],
        'gym_billing_sync' => ['gym-billing', ['gym_uuid']],
        'security_ip_rules_block_upsert' => ['ip-block', ['ip_address']],
        'security_ip_rules_block_remove' => ['ip-block', ['ip_address']],
        'security_ip_rules_whitelist_upsert' => ['ip-allow', ['cidr']],
        'security_ip_rules_whitelist_remove' => ['ip-allow', ['cidr']],
        'auth_logout_sync' => ['logout', ['user_uuid', 'email']],
        'auth_logout_user' => ['logout', ['user_uuid', 'email']],
    ];

    /**
     * Every job stopped on purpose (not a failed delivery) has a last_error
     * that starts with this, so the queue page can tell them apart.
     */
    public const NOT_SENT_PREFIX = 'Not sent:';

    private const NOT_SENT_REPLACED = 'Not sent: a newer change to the same item replaced it.';

    private const IP_BLOCK_UPSERT_EVENT = 'security_ip_rules_block_upsert';

    private const OWNER_ACTION_EVENT_PREFIX = 'gym_owner_action_';

    /** Owner account fields an admin_update owner action can change. */
    private const OWNER_UPDATE_FIELDS = [
        'name',
        'first_name',
        'last_name',
        'email',
        'phone',
        'is_active',
        'email_verified',
        'password',
        'revoke_sessions',
    ];

    private ?bool $canPersistJobs = null;

    public function __construct(
        private readonly ServerConnector $connector,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     * @return array{
     *   success: bool,
     *   queued: bool,
     *   message: string,
     *   idempotency_key: string,
     *   response_json?: array<string,mixed>,
     *   job_id?: int
     * }
     */
    public function dispatchToNodeOrQueue(
        ServerNode $node,
        string $eventType,
        string $endpoint,
        array $payload,
        string $direction = 'admin_to_client',
        int $timeoutSeconds = 30,
        ?string $idempotencyKey = null,
        bool $queueOnFailure = true,
        ?array $auditPayload = null,
        bool $persistDelivered = true,
        ?int $maxAttempts = null,
    ): array {
        [$payloadWithKey, $resolvedIdempotencyKey] = $this->withIdempotencyKey($payload, $idempotencyKey);
        $storagePayload = $this->resolveStoragePayload(
            payloadWithKey: $payloadWithKey,
            resolvedIdempotencyKey: $resolvedIdempotencyKey,
            queueOnFailure: $queueOnFailure,
            auditPayload: $auditPayload,
        );

        try {
            // Use postToNode so transport can retry the same target node over a
            // direct origin path when proxy transport fails.
            $response = $this->connector->postToNode($node, $endpoint, $payloadWithKey);

            if ($this->isSuccessfulSyncResponse($response)) {
                $body = $response->json();
                $jobId = null;
                if ($persistDelivered) {
                    $jobId = $this->recordNodeJobOutcome(
                        node: $node,
                        direction: $direction,
                        eventType: $eventType,
                        endpoint: $endpoint,
                        payload: $storagePayload,
                        idempotencyKey: $resolvedIdempotencyKey,
                        status: ClusterSyncJob::STATUS_DELIVERED,
                        attempts: 1,
                        maxAttempts: 1,
                        nextAttemptAt: null,
                        lastAttemptAt: now(),
                        lastHttpStatus: $response->status(),
                        lastError: null,
                        deliveredAt: now(),
                    );
                }

                $result = [
                    'success' => true,
                    'queued' => false,
                    'message' => 'Sync delivered immediately.',
                    'idempotency_key' => $resolvedIdempotencyKey,
                    'response_json' => is_array($body) ? $body : [],
                ];

                if (is_int($jobId)) {
                    $result['job_id'] = $jobId;
                }

                return $result;
            }

            $error = $this->buildErrorFromResponse($response);
            $responsePayload = $response->json();
            $responseJson = is_array($responsePayload) ? $responsePayload : [];

            if ($queueOnFailure) {
                return $this->queueNodeJob(
                    node: $node,
                    direction: $direction,
                    eventType: $eventType,
                    endpoint: $endpoint,
                    payload: $payloadWithKey,
                    idempotencyKey: $resolvedIdempotencyKey,
                    error: $error,
                    statusCode: $response->status(),
                    maxAttempts: $maxAttempts,
                );
            }

            return $this->recordNodeFailureWithoutQueue(
                node: $node,
                direction: $direction,
                eventType: $eventType,
                endpoint: $endpoint,
                payload: $storagePayload,
                idempotencyKey: $resolvedIdempotencyKey,
                error: $error,
                statusCode: $response->status(),
                responseJson: $responseJson,
            );
        } catch (\Throwable $e) {
            $error = 'Connection error: '.mb_substr($e->getMessage(), 0, 500);

            if ($queueOnFailure) {
                return $this->queueNodeJob(
                    node: $node,
                    direction: $direction,
                    eventType: $eventType,
                    endpoint: $endpoint,
                    payload: $payloadWithKey,
                    idempotencyKey: $resolvedIdempotencyKey,
                    error: $error,
                    statusCode: null,
                    maxAttempts: $maxAttempts,
                );
            }

            return $this->recordNodeFailureWithoutQueue(
                node: $node,
                direction: $direction,
                eventType: $eventType,
                endpoint: $endpoint,
                payload: $storagePayload,
                idempotencyKey: $resolvedIdempotencyKey,
                error: $error,
                statusCode: null,
                responseJson: [],
            );
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{
     *   success: bool,
     *   queued: bool,
     *   message: string,
     *   idempotency_key: string,
     *   response_json?: array<string,mixed>,
     *   job_id?: int
     * }
     */
    public function dispatchToAdminOrQueue(
        string $eventType,
        string $endpoint,
        array $payload,
        string $direction = 'client_to_admin',
        int $timeoutSeconds = 30,
        ?string $idempotencyKey = null,
        bool $queueOnFailure = true,
        ?array $auditPayload = null,
        bool $persistDelivered = true,
    ): array {
        [$payloadWithKey, $resolvedIdempotencyKey] = $this->withIdempotencyKey($payload, $idempotencyKey);
        $storagePayload = $this->resolveStoragePayload(
            payloadWithKey: $payloadWithKey,
            resolvedIdempotencyKey: $resolvedIdempotencyKey,
            queueOnFailure: $queueOnFailure,
            auditPayload: $auditPayload,
        );

        try {
            $response = $this->connector
                ->toAdmin()
                ->timeout($timeoutSeconds)
                ->post($endpoint, $payloadWithKey);

            if ($this->isSuccessfulSyncResponse($response)) {
                $body = $response->json();
                $jobId = null;
                if ($persistDelivered) {
                    $jobId = $this->recordAdminJobOutcome(
                        direction: $direction,
                        eventType: $eventType,
                        endpoint: $endpoint,
                        payload: $storagePayload,
                        idempotencyKey: $resolvedIdempotencyKey,
                        status: ClusterSyncJob::STATUS_DELIVERED,
                        attempts: 1,
                        maxAttempts: 1,
                        nextAttemptAt: null,
                        lastAttemptAt: now(),
                        lastHttpStatus: $response->status(),
                        lastError: null,
                        deliveredAt: now(),
                    );
                }

                $result = [
                    'success' => true,
                    'queued' => false,
                    'message' => 'Sync delivered immediately.',
                    'idempotency_key' => $resolvedIdempotencyKey,
                    'response_json' => is_array($body) ? $body : [],
                ];

                if (is_int($jobId)) {
                    $result['job_id'] = $jobId;
                }

                return $result;
            }

            $error = $this->buildErrorFromResponse($response);
            $responsePayload = $response->json();
            $responseJson = is_array($responsePayload) ? $responsePayload : [];

            if ($queueOnFailure) {
                return $this->queueAdminJob(
                    direction: $direction,
                    eventType: $eventType,
                    endpoint: $endpoint,
                    payload: $payloadWithKey,
                    idempotencyKey: $resolvedIdempotencyKey,
                    error: $error,
                    statusCode: $response->status(),
                );
            }

            return $this->recordAdminFailureWithoutQueue(
                direction: $direction,
                eventType: $eventType,
                endpoint: $endpoint,
                payload: $storagePayload,
                idempotencyKey: $resolvedIdempotencyKey,
                error: $error,
                statusCode: $response->status(),
                responseJson: $responseJson,
            );
        } catch (\Throwable $e) {
            $error = 'Connection error: '.mb_substr($e->getMessage(), 0, 500);

            if ($queueOnFailure) {
                return $this->queueAdminJob(
                    direction: $direction,
                    eventType: $eventType,
                    endpoint: $endpoint,
                    payload: $payloadWithKey,
                    idempotencyKey: $resolvedIdempotencyKey,
                    error: $error,
                    statusCode: null,
                );
            }

            return $this->recordAdminFailureWithoutQueue(
                direction: $direction,
                eventType: $eventType,
                endpoint: $endpoint,
                payload: $storagePayload,
                idempotencyKey: $resolvedIdempotencyKey,
                error: $error,
                statusCode: null,
                responseJson: [],
            );
        }
    }

    /**
     * @return array{processed: int, delivered: int, retried: int, failed: int, skipped: int}
     */
    public function processDueJobs(int $limit = 100): array
    {
        $stats = [
            'processed' => 0,
            'delivered' => 0,
            'retried' => 0,
            'failed' => 0,
            // Stopped on purpose (reasonNotToSend), not a failed delivery.
            'skipped' => 0,
        ];

        if (! $this->canPersistJobs()) {
            return $stats;
        }

        try {
            $jobs = ClusterSyncJob::query()
                ->due()
                ->orderBy('id')
                ->limit(max(1, $limit))
                ->get();
        } catch (\Throwable $e) {
            Log::error('Cluster sync job query failed.', [
                'message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return $stats;
        }

        foreach ($jobs as $job) {
            try {
                $stats['processed']++;

                $job->attempts = (int) $job->attempts + 1;
                $job->status = ClusterSyncJob::STATUS_RETRYING;
                $job->last_attempt_at = now();
                $job->save();

                $attemptResult = $this->attemptJobDelivery($job);
                if ($attemptResult['delivered']) {
                    $stats['delivered']++;

                    continue;
                }

                if ($attemptResult['skipped'] ?? false) {
                    $stats['skipped']++;
                } elseif ($attemptResult['failed_terminal']) {
                    $stats['failed']++;
                } else {
                    $stats['retried']++;
                }
            } catch (\Throwable $e) {
                Log::error('Cluster sync job processing failed.', [
                    'job_id' => $job->id ?? null,
                    'job_uuid' => $job->uuid ?? null,
                    'event_type' => $job->event_type ?? null,
                    'endpoint' => $job->endpoint ?? null,
                    'message' => mb_substr($e->getMessage(), 0, 500),
                ]);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * @return array{delivered: bool, failed_terminal: bool, skipped?: bool}
     */
    private function attemptJobDelivery(ClusterSyncJob $job): array
    {
        try {
            $reasonNotToSend = $this->reasonNotToSend($job);
            if ($reasonNotToSend !== null) {
                $job->status = ClusterSyncJob::STATUS_FAILED;
                $job->next_attempt_at = null;
                $job->last_http_status = null;
                $job->last_error = $reasonNotToSend;
                $job->save();

                Log::info('Cluster sync job not sent.', [
                    'job_id' => $job->id,
                    'event_type' => $job->event_type,
                    'reason' => $reasonNotToSend,
                ]);

                return [
                    'delivered' => false,
                    'failed_terminal' => true,
                    'skipped' => true,
                ];
            }

            $response = $this->dispatchJobRequest($job);
            if ($this->isSuccessfulSyncResponse($response)) {
                $job->status = ClusterSyncJob::STATUS_DELIVERED;
                $job->delivered_at = now();
                $job->next_attempt_at = null;
                $job->last_http_status = $response->status();
                $job->last_error = null;
                $job->save();

                return [
                    'delivered' => true,
                    'failed_terminal' => false,
                ];
            }

            $error = $this->buildErrorFromResponse($response);

            return $this->markAttemptFailure($job, $error, $response->status());
        } catch (\Throwable $e) {
            return $this->markAttemptFailure(
                $job,
                'Connection error: '.mb_substr($e->getMessage(), 0, 500),
                null,
            );
        }
    }

    /**
     * Whether a request body is a copy with the passwords and secrets taken
     * out: it carries the marker, or the redaction text itself. Only for the
     * owner action and partner settings requests, whose callers saved such
     * copies. For a queued job use jobHoldsRedactedCopy().
     */
    public static function holdsRedactedCopy(mixed $payload): bool
    {
        if (! is_array($payload)) {
            return false;
        }

        return self::hasRedactedCopyMarker($payload) || self::containsRedactedText($payload);
    }

    /**
     * Whether a queued job holds a copy with the passwords and secrets taken
     * out. Such a job must never be sent: the node would store "[REDACTED]"
     * as the owner's password or as its partner secrets. Jobs saved before
     * the marker existed are caught by the redaction text itself, but only
     * for the jobs whose callers ever saved such copies.
     */
    public static function jobHoldsRedactedCopy(ClusterSyncJob $job): bool
    {
        $payload = $job->payload;
        if (! is_array($payload)) {
            return false;
        }

        if (self::hasRedactedCopyMarker($payload)) {
            return true;
        }

        return self::savesRedactedCopies((string) $job->event_type) && self::containsRedactedText($payload);
    }

    /**
     * @param  array<mixed>  $payload
     */
    private static function hasRedactedCopyMarker(array $payload): bool
    {
        return ($payload[self::REDACTED_COPY_MARKER] ?? false) === true;
    }

    private static function savesRedactedCopies(string $eventType): bool
    {
        if (in_array($eventType, self::REDACTED_COPY_EVENTS, true)) {
            return true;
        }

        foreach (self::REDACTED_COPY_EVENT_PREFIXES as $prefix) {
            if (str_starts_with($eventType, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $payload
     */
    private static function containsRedactedText(array $payload): bool
    {
        $found = false;
        array_walk_recursive($payload, static function (mixed $value) use (&$found): void {
            if ($value === self::REDACTED_VALUE) {
                $found = true;
            }
        });

        return $found;
    }

    /**
     * Why a queued job must not be sent now, or null to send it. A job may
     * also be rewritten first: an owner action narrowed to the fields no newer
     * action has set since, or an IP block that still has to end sessions.
     *
     * Only newer jobs that were delivered count. Two jobs that are both still
     * waiting are sent in the order they were made, which leaves the node in
     * the newest state; and a newer job that never arrives (it fails for good,
     * or the node refuses it until the older one has gone through, as
     * onboarding does until the owner is approved) must not stop an older one.
     */
    private function reasonNotToSend(ClusterSyncJob $job): ?string
    {
        $payload = is_array($job->payload) ? $job->payload : [];

        if (self::jobHoldsRedactedCopy($job)) {
            return 'Not sent: this job was saved with its passwords and secrets taken out. Make the change again where it was first made.';
        }

        if ($this->hasNewerReplacement($job, $payload)) {
            return self::NOT_SENT_REPLACED;
        }

        if (str_starts_with((string) $job->event_type, self::OWNER_ACTION_EVENT_PREFIX)) {
            return $this->narrowOwnerActionToFieldsNotSetSince($job, $payload);
        }

        return null;
    }

    /**
     * Whether a job was stopped on purpose rather than failing to arrive:
     * saved without its secrets, or replaced by a newer change. Sending it
     * again would only be stopped again.
     */
    public static function wasSkippedOnPurpose(ClusterSyncJob $job): bool
    {
        return $job->status === ClusterSyncJob::STATUS_FAILED
            && str_starts_with((string) $job->last_error, self::NOT_SENT_PREFIX);
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function hasNewerReplacement(ClusterSyncJob $job, array $payload): bool
    {
        $definition = self::REPLACEABLE_EVENTS[(string) $job->event_type] ?? null;
        if ($definition === null) {
            return false;
        }

        [$group, $fields] = $definition;
        $sameGroup = array_keys(array_filter(
            self::REPLACEABLE_EVENTS,
            static fn (array $candidate): bool => $candidate[0] === $group,
        ));

        foreach ($fields as $field) {
            $value = $payload[$field] ?? null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $newer = $this->newerDeliveredJobsForSameTarget($job)
                ->whereIn('event_type', $sameGroup)
                ->where('payload->'.$field, $value);

            if (! $newer->exists()) {
                return false;
            }

            if ((string) $job->event_type === self::IP_BLOCK_UPSERT_EVENT && $this->asksToEndSessions($payload)) {
                return $this->blockNoLongerNeedsToEndSessions(
                    $job,
                    $payload,
                    $newer->orderByDesc('id')->get(['id', 'event_type', 'payload']),
                );
            }

            return true;
        }

        return false;
    }

    /**
     * Jobs saved after this one for the same admin node or client node that
     * reached it.
     */
    private function newerDeliveredJobsForSameTarget(ClusterSyncJob $job): Builder
    {
        $query = ClusterSyncJob::query()
            ->where('id', '>', (int) $job->id)
            ->where('status', ClusterSyncJob::STATUS_DELIVERED)
            ->where('target_kind', (string) $job->target_kind);

        if ($job->target_kind !== ClusterSyncJob::TARGET_ADMIN) {
            $targetNodeUuid = trim((string) $job->target_node_uuid);
            if ($targetNodeUuid !== '') {
                $query->where('target_node_uuid', $targetNodeUuid);
            } else {
                $query->where('target_url', (string) $job->target_url);
            }
        }

        return $query;
    }

    /**
     * An older IP block that also asked to end the sessions from that IP.
     * Newer blocks that reached the node set the block itself, but ended
     * sessions only if they asked to as well. Returns true when the older
     * block has nothing left to do. Otherwise it is rewritten to the newest
     * block's details plus its own request to end sessions, so the block
     * stays as the admin last set it and the sessions still end.
     *
     * @param  array<string,mixed>  $payload
     * @param  Collection<int, ClusterSyncJob>  $newerDelivered  newest first
     */
    private function blockNoLongerNeedsToEndSessions(ClusterSyncJob $job, array $payload, Collection $newerDelivered): bool
    {
        $newest = $newerDelivered->first();
        if (! $newest instanceof ClusterSyncJob || (string) $newest->event_type !== self::IP_BLOCK_UPSERT_EVENT) {
            // The admin has unblocked the IP since.
            return true;
        }

        $sessionRole = $this->sessionRole($payload);
        foreach ($newerDelivered as $newerJob) {
            $newerPayload = is_array($newerJob->payload) ? $newerJob->payload : [];
            if ((string) $newerJob->event_type !== self::IP_BLOCK_UPSERT_EVENT || ! $this->asksToEndSessions($newerPayload)) {
                continue;
            }

            $newerRole = $this->sessionRole($newerPayload);
            if ($newerRole === null || $newerRole === $sessionRole) {
                // Those sessions were ended after this block asked for it.
                return true;
            }
        }

        $newestPayload = is_array($newest->payload) ? $newest->payload : [];
        $job->payload = array_merge($newestPayload, [
            'terminate_sessions' => true,
            'session_role' => $sessionRole,
            'idempotency_key' => $payload['idempotency_key'] ?? ($newestPayload['idempotency_key'] ?? null),
        ]);
        $job->save();

        return false;
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function asksToEndSessions(array $payload): bool
    {
        return filter_var($payload['terminate_sessions'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function sessionRole(array $payload): ?string
    {
        $role = is_string($payload['session_role'] ?? null) ? trim($payload['session_role']) : '';

        return $role !== '' ? $role : null;
    }

    /**
     * An owner action changes only the fields it carries. A newer owner action
     * for the same gym that reached the node has already set its own fields,
     * so those parts of an older action are out of date: a queued suspension
     * sent after the admin re-activated the owner would switch the gym off
     * again. Take those fields out of the older action, or skip it when
     * nothing else is left.
     *
     * @param  array<string,mixed>  $payload
     */
    private function narrowOwnerActionToFieldsNotSetSince(ClusterSyncJob $job, array $payload): ?string
    {
        $gymUuid = is_string($payload['gym_uuid'] ?? null) ? trim($payload['gym_uuid']) : '';
        if ($gymUuid === '') {
            return null;
        }

        $newerJobs = $this->newerDeliveredJobsForSameTarget($job)
            ->where('event_type', 'like', self::OWNER_ACTION_EVENT_PREFIX.'%')
            ->where('payload->gym_uuid', $gymUuid)
            ->orderByDesc('id')
            ->get(['id', 'payload']);

        $setSince = [];
        $sessionsEndedSince = false;
        foreach ($newerJobs as $newerJob) {
            $newerPayload = is_array($newerJob->payload) ? $newerJob->payload : [];
            array_push($setSince, ...$this->ownerActionFields($newerPayload));
            $sessionsEndedSince = $sessionsEndedSince || $this->ownerActionEndsSessions($newerPayload);
        }

        // Signing the owner out is a one-off request, not a setting that a
        // newer change overwrites: a newer revoke_sessions of false did not
        // end anything. The request is spent only when a newer change ended
        // the owner's sessions on the node (a sign-out, a suspension, a new
        // password). After any other change it is still sent. Ending sessions
        // the owner started since is safer than leaving open the ones the
        // admin asked to end.
        $setSince = array_values(array_diff($setSince, ['revoke_sessions']));
        if ($sessionsEndedSince) {
            $setSince[] = 'revoke_sessions';
        }

        if ($setSince === []) {
            return null;
        }

        $replaced = 'Not sent: a newer change to the same gym owner replaced it.';
        if (in_array('*', $setSince, true)) {
            return $replaced;
        }

        $action = (string) ($payload['action'] ?? '');
        if (in_array($action, ['approve', 'activate_onboarding'], true)) {
            // These switch the account on. They are out of date only when
            // the latest change since switched it off. A newer approve or
            // onboarding agrees with them, and onboarding needs the approval
            // on the node first.
            return $this->ownerSwitchedOffSince($newerJobs) ? $replaced : null;
        }

        if ($action === 'delete') {
            // A newer action that said whether the account is on has the
            // last word.
            return in_array('is_active', $setSince, true) ? $replaced : null;
        }

        if ($action !== 'admin_update') {
            return null;
        }

        if (array_diff($this->ownerActionFields($payload), $setSince) === []) {
            return $replaced;
        }

        $narrowed = array_diff_key($payload, array_flip($setSince));
        if ($narrowed !== $payload) {
            $job->payload = $narrowed;
            $job->save();
        }

        return null;
    }

    /**
     * Whether the node ended the owner's sessions when it applied this owner
     * action (ClusterController::adminGymOwnerAction): a delete, a sign-out
     * asked for, a suspension (is_active sent and not true) or a new
     * password.
     *
     * @param  array<string,mixed>  $payload
     */
    private function ownerActionEndsSessions(array $payload): bool
    {
        return match ((string) ($payload['action'] ?? '')) {
            'delete' => true,
            'admin_update' => filter_var($payload['revoke_sessions'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || (array_key_exists('is_active', $payload) && ! filter_var($payload['is_active'], FILTER_VALIDATE_BOOLEAN))
                || (is_string($payload['password'] ?? null) && trim($payload['password']) !== ''),
            default => false,
        };
    }

    /**
     * Whether the latest of these owner actions (newest first) that said if
     * the account is on switched it off.
     *
     * @param  Collection<int, ClusterSyncJob>  $newerJobs
     */
    private function ownerSwitchedOffSince(Collection $newerJobs): bool
    {
        foreach ($newerJobs as $newerJob) {
            $newerPayload = is_array($newerJob->payload) ? $newerJob->payload : [];
            $newerAction = (string) ($newerPayload['action'] ?? '');

            if (in_array($newerAction, ['approve', 'activate_onboarding'], true)) {
                return false;
            }

            if ($newerAction === 'admin_update' && array_key_exists('is_active', $newerPayload)) {
                return ! filter_var($newerPayload['is_active'], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return false;
    }

    /**
     * The owner account fields an owner action sets. '*' means all of them.
     *
     * email_verified only ever marks the email as checked on the node, and
     * the admin's form always sends it. So it counts as set only when it is
     * true: a newer change with it unticked must not take a queued check out
     * of an older action.
     *
     * @param  array<string,mixed>  $payload
     * @return list<string>
     */
    private function ownerActionFields(array $payload): array
    {
        return match ((string) ($payload['action'] ?? '')) {
            'approve' => ['is_active', 'approved_by'],
            'activate_onboarding' => ['is_active', 'account_status'],
            'delete' => ['*'],
            'admin_update' => array_values(array_filter(
                self::OWNER_UPDATE_FIELDS,
                static fn (string $field): bool => array_key_exists($field, $payload)
                    && ($field !== 'email_verified' || filter_var($payload[$field], FILTER_VALIDATE_BOOLEAN)),
            )),
            default => [],
        };
    }

    private function dispatchJobRequest(ClusterSyncJob $job): Response
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $endpoint = (string) $job->endpoint;

        if ($job->target_kind === ClusterSyncJob::TARGET_ADMIN) {
            return $this->connector
                ->toAdmin()
                ->timeout(30)
                ->post($endpoint, $payload);
        }

        $node = null;
        if (is_string($job->target_node_uuid) && trim($job->target_node_uuid) !== '') {
            $node = ServerNode::query()->where('uuid', trim($job->target_node_uuid))->first();
        }

        if (! $node && is_string($job->target_url) && trim($job->target_url) !== '') {
            $node = ServerNode::query()
                ->where('url', trim((string) $job->target_url))
                ->first();
        }

        if (! $node) {
            throw new \RuntimeException('Target node not found.');
        }

        // Keep retry delivery consistent with immediate dispatch behavior.
        return $this->connector->postToNode($node, $endpoint, $payload);
    }

    /**
     * @return array{delivered: bool, failed_terminal: bool}
     */
    private function markAttemptFailure(ClusterSyncJob $job, string $error, ?int $statusCode): array
    {
        $job->last_error = $error;
        $job->last_http_status = $statusCode;

        if ((int) $job->attempts >= (int) $job->max_attempts) {
            $job->status = ClusterSyncJob::STATUS_FAILED;
            $job->next_attempt_at = null;
            $job->save();

            // Nothing tries this job again by itself, so say so where it is seen.
            Log::error('Cluster sync job gave up after its last attempt.', [
                'job_id' => $job->id,
                'job_uuid' => $job->uuid,
                'event_type' => $job->event_type,
                'target_node_uuid' => $job->target_node_uuid,
                'attempts' => (int) $job->attempts,
                'last_error' => mb_substr($error, 0, 300),
            ]);

            return [
                'delivered' => false,
                'failed_terminal' => true,
            ];
        }

        $job->status = ClusterSyncJob::STATUS_RETRYING;
        $job->next_attempt_at = now()->addSeconds($this->backoffSeconds((int) $job->attempts));
        $job->save();

        return [
            'delivered' => false,
            'failed_terminal' => false,
        ];
    }

    private function backoffSeconds(int $attempt): int
    {
        $boundedAttempt = max(1, min($attempt, 10));

        return min(1800, 20 * (2 ** ($boundedAttempt - 1)));
    }

    private function isSuccessfulSyncResponse(Response $response): bool
    {
        if (! $response->successful()) {
            return false;
        }

        $success = $response->json('success');
        if (is_bool($success)) {
            return $success;
        }

        // Backward compatibility for internal endpoints that return 200 without success field.
        return true;
    }

    private function buildErrorFromResponse(Response $response): string
    {
        $message = $response->json('message');
        if (! is_string($message) || trim($message) === '') {
            $message = $response->body();
        }

        return 'HTTP '.$response->status().': '.mb_substr(trim((string) $message), 0, 500);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{success: bool, queued: bool, message: string, idempotency_key: string, job_id?: int}
     */
    private function queueNodeJob(
        ServerNode $node,
        string $direction,
        string $eventType,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        string $error,
        ?int $statusCode,
        ?int $maxAttempts = null,
    ): array {
        $jobId = $this->recordNodeJobOutcome(
            node: $node,
            direction: $direction,
            eventType: $eventType,
            endpoint: $endpoint,
            payload: $payload,
            idempotencyKey: $idempotencyKey,
            status: ClusterSyncJob::STATUS_PENDING,
            attempts: 0,
            maxAttempts: max(1, $maxAttempts ?? self::DEFAULT_MAX_ATTEMPTS),
            nextAttemptAt: now(),
            lastAttemptAt: null,
            lastHttpStatus: $statusCode,
            lastError: $error,
            deliveredAt: null,
        );

        if (! is_int($jobId)) {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'Sync failed and could not be queued.',
                'idempotency_key' => $idempotencyKey,
            ];
        }

        return [
            'success' => true,
            'queued' => true,
            'message' => 'Sync queued due to connectivity/remote error.',
            'idempotency_key' => $idempotencyKey,
            'job_id' => $jobId,
        ];
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $responseJson
     * @return array{success: bool, queued: bool, message: string, idempotency_key: string, response_json?: array<string,mixed>, job_id?: int}
     */
    private function recordNodeFailureWithoutQueue(
        ServerNode $node,
        string $direction,
        string $eventType,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        string $error,
        ?int $statusCode,
        array $responseJson = [],
    ): array {
        $jobId = $this->recordNodeJobOutcome(
            node: $node,
            direction: $direction,
            eventType: $eventType,
            endpoint: $endpoint,
            payload: $payload,
            idempotencyKey: $idempotencyKey,
            status: ClusterSyncJob::STATUS_FAILED,
            attempts: 1,
            maxAttempts: 1,
            nextAttemptAt: null,
            lastAttemptAt: now(),
            lastHttpStatus: $statusCode,
            lastError: $error,
            deliveredAt: null,
        );

        $result = [
            'success' => false,
            'queued' => false,
            'message' => $error,
            'idempotency_key' => $idempotencyKey,
        ];

        if ($responseJson !== []) {
            $result['response_json'] = $responseJson;
        }

        if (is_int($jobId)) {
            $result['job_id'] = $jobId;
        }

        return $result;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{success: bool, queued: bool, message: string, idempotency_key: string, job_id?: int}
     */
    private function queueAdminJob(
        string $direction,
        string $eventType,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        string $error,
        ?int $statusCode,
    ): array {
        $jobId = $this->recordAdminJobOutcome(
            direction: $direction,
            eventType: $eventType,
            endpoint: $endpoint,
            payload: $payload,
            idempotencyKey: $idempotencyKey,
            status: ClusterSyncJob::STATUS_PENDING,
            attempts: 0,
            maxAttempts: self::DEFAULT_MAX_ATTEMPTS,
            nextAttemptAt: now(),
            lastAttemptAt: null,
            lastHttpStatus: $statusCode,
            lastError: $error,
            deliveredAt: null,
        );

        if (! is_int($jobId)) {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'Sync failed and could not be queued.',
                'idempotency_key' => $idempotencyKey,
            ];
        }

        return [
            'success' => true,
            'queued' => true,
            'message' => 'Sync queued due to connectivity/remote error.',
            'idempotency_key' => $idempotencyKey,
            'job_id' => $jobId,
        ];
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $responseJson
     * @return array{success: bool, queued: bool, message: string, idempotency_key: string, response_json?: array<string,mixed>, job_id?: int}
     */
    private function recordAdminFailureWithoutQueue(
        string $direction,
        string $eventType,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        string $error,
        ?int $statusCode,
        array $responseJson = [],
    ): array {
        $jobId = $this->recordAdminJobOutcome(
            direction: $direction,
            eventType: $eventType,
            endpoint: $endpoint,
            payload: $payload,
            idempotencyKey: $idempotencyKey,
            status: ClusterSyncJob::STATUS_FAILED,
            attempts: 1,
            maxAttempts: 1,
            nextAttemptAt: null,
            lastAttemptAt: now(),
            lastHttpStatus: $statusCode,
            lastError: $error,
            deliveredAt: null,
        );

        $result = [
            'success' => false,
            'queued' => false,
            'message' => $error,
            'idempotency_key' => $idempotencyKey,
        ];

        if ($responseJson !== []) {
            $result['response_json'] = $responseJson;
        }

        if (is_int($jobId)) {
            $result['job_id'] = $jobId;
        }

        return $result;
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function recordNodeJobOutcome(
        ServerNode $node,
        string $direction,
        string $eventType,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        string $status,
        int $attempts,
        int $maxAttempts,
        ?\DateTimeInterface $nextAttemptAt,
        ?\DateTimeInterface $lastAttemptAt,
        ?int $lastHttpStatus,
        ?string $lastError,
        ?\DateTimeInterface $deliveredAt,
    ): ?int {
        $job = $this->createJobRecord([
            'direction' => $direction,
            'event_type' => $eventType,
            'idempotency_key' => $idempotencyKey,
            'status' => $status,
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'source_node_uuid' => (string) (config('cluster.node_id') ?? ''),
            'target_node_uuid' => (string) $node->uuid,
            'target_url' => (string) $node->url,
            'method' => 'POST',
            'endpoint' => $endpoint,
            'payload' => $payload,
            'attempts' => $attempts,
            'max_attempts' => $maxAttempts,
            'next_attempt_at' => $nextAttemptAt,
            'last_attempt_at' => $lastAttemptAt,
            'last_http_status' => $lastHttpStatus,
            'last_error' => $lastError,
            'delivered_at' => $deliveredAt,
        ]);

        return $job?->id !== null ? (int) $job->id : null;
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function recordAdminJobOutcome(
        string $direction,
        string $eventType,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        string $status,
        int $attempts,
        int $maxAttempts,
        ?\DateTimeInterface $nextAttemptAt,
        ?\DateTimeInterface $lastAttemptAt,
        ?int $lastHttpStatus,
        ?string $lastError,
        ?\DateTimeInterface $deliveredAt,
    ): ?int {
        $job = $this->createJobRecord([
            'direction' => $direction,
            'event_type' => $eventType,
            'idempotency_key' => $idempotencyKey,
            'status' => $status,
            'target_kind' => ClusterSyncJob::TARGET_ADMIN,
            'source_node_uuid' => (string) (config('cluster.node_id') ?? ''),
            'target_node_uuid' => null,
            'target_url' => $this->resolveAdminTargetUrlForAudit(),
            'method' => 'POST',
            'endpoint' => $endpoint,
            'payload' => $payload,
            'attempts' => $attempts,
            'max_attempts' => $maxAttempts,
            'next_attempt_at' => $nextAttemptAt,
            'last_attempt_at' => $lastAttemptAt,
            'last_http_status' => $lastHttpStatus,
            'last_error' => $lastError,
            'delivered_at' => $deliveredAt,
        ]);

        return $job?->id !== null ? (int) $job->id : null;
    }

    private function resolveAdminTargetUrlForAudit(): ?string
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            return null;
        }

        $node = ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first(['url']);
        $url = trim((string) ($node?->url ?? ''));

        return $url !== '' ? $url : null;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{0: array<string,mixed>, 1: string}
     */
    private function withIdempotencyKey(array $payload, ?string $idempotencyKey): array
    {
        $resolved = is_string($idempotencyKey) && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : (is_string($payload['idempotency_key'] ?? null) && trim((string) $payload['idempotency_key']) !== ''
                ? trim((string) $payload['idempotency_key'])
                : (string) \Illuminate\Support\Str::uuid());

        $payload['idempotency_key'] = $resolved;

        return [$payload, $resolved];
    }

    /**
     * @param  array<string,mixed>  $payloadWithKey
     * @param  array<string,mixed>|null  $auditPayload
     * @return array<string,mixed>
     */
    private function resolveStoragePayload(
        array $payloadWithKey,
        string $resolvedIdempotencyKey,
        bool $queueOnFailure,
        ?array $auditPayload,
    ): array {
        if ($queueOnFailure || ! is_array($auditPayload)) {
            return $payloadWithKey;
        }

        [$auditWithKey] = $this->withIdempotencyKey($auditPayload, $resolvedIdempotencyKey);
        // Mark the copy so nothing ever sends it (see jobHoldsRedactedCopy).
        $auditWithKey[self::REDACTED_COPY_MARKER] = true;

        return $auditWithKey;
    }

    /**
     * @param  array<string,mixed>  $attributes
     */
    private function createJobRecord(array $attributes): ?ClusterSyncJob
    {
        if (! $this->canPersistJobs()) {
            return null;
        }

        try {
            return ClusterSyncJob::query()->create($attributes);
        } catch (\Throwable $e) {
            Log::warning('Cluster sync job persistence failed.', [
                'event_type' => $attributes['event_type'] ?? null,
                'direction' => $attributes['direction'] ?? null,
                'endpoint' => $attributes['endpoint'] ?? null,
                'status' => $attributes['status'] ?? null,
                'message' => mb_substr($e->getMessage(), 0, 220),
            ]);

            return null;
        }
    }

    private function canPersistJobs(): bool
    {
        if ($this->canPersistJobs !== null) {
            return $this->canPersistJobs;
        }

        try {
            $this->canPersistJobs = Schema::hasTable('cluster_sync_jobs');
        } catch (\Throwable $e) {
            Log::warning('Could not verify cluster_sync_jobs table availability.', [
                'message' => mb_substr($e->getMessage(), 0, 220),
            ]);
            $this->canPersistJobs = false;
        }

        return $this->canPersistJobs;
    }
}
