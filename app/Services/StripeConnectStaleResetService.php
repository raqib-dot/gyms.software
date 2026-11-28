<?php

namespace App\Services;

use App\Models\GymPaymentConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Disconnects gym Stripe Connect links that the current platform keys can no longer use.
 *
 * This happens when the platform Stripe account or partner sandbox is swapped: every
 * stored connected-account ID and OAuth access token then belongs to the old platform,
 * so the gym looks "connected" but no charge or account read can ever succeed. Resetting
 * the link flips the connection to disconnected so the gym can run the connect flow again.
 *
 * Only a definite answer from Stripe resets a connection: an account the current key is
 * not allowed to see, or a token Stripe rejects as invalid. Network failures and other
 * ambiguous errors leave the connection alone.
 */
class StripeConnectStaleResetService
{
    public const REASON_ACCOUNT_UNREACHABLE = 'account_unreachable';

    public const REASON_TOKEN_REVOKED = 'token_revoked';

    private const VERDICT_OK = 'ok';

    private const VERDICT_GONE = 'gone';

    private const VERDICT_UNKNOWN = 'unknown';

    public function __construct(
        private readonly StripeBillingConfigService $stripeBillingConfig,
    ) {
    }

    /**
     * Check every connected Stripe link on this node and reset the stale ones.
     *
     * With $skipGymsAssignedToClientNodes the sweep leaves connections of gyms
     * hosted on client nodes alone: those rows are admin-local shadows, and the
     * hosting node's own sweep is the authority on them.
     *
     * @return array{checked: int, stale: int, rows: list<array{
     *   gym_id: int,
     *   gym_uuid: string,
     *   gym_name: string,
     *   account_id: string,
     *   environment: string,
     *   reason: string,
     *   description: string
     * }>}
     */
    public function sweep(?int $gymId = null, bool $dryRun = false, bool $skipGymsAssignedToClientNodes = false): array
    {
        if (! GymPaymentConnection::storageReady()) {
            return ['checked' => 0, 'stale' => 0, 'rows' => []];
        }

        $platformSecret = trim((string) ($this->stripeBillingConfig->resolveConfig()['secret'] ?? ''));

        $query = GymPaymentConnection::query()
            ->with('gym')
            ->where('provider', 'stripe')
            ->where('status', 'connected')
            // This sweep asks whether the OAuth grant a gym gave us still
            // works. Accounts the platform created never gave one, and the
            // account probe below is the wrong question for them, so leave
            // them to StripeConnectedAccountService::refreshAccountStatus.
            ->where(function ($scoped): void {
                $scoped->where('connection_type', '!=', StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM)
                    ->orWhereNull('connection_type');
            })
            ->orderBy('gym_id');

        if ($gymId !== null) {
            $query->where('gym_id', $gymId);
        }

        if ($skipGymsAssignedToClientNodes) {
            $query->whereHas('gym', fn ($gymQuery) => $gymQuery->whereNull('server_node_id'));
        }

        $connections = $query->get();
        $rows = [];

        foreach ($connections as $connection) {
            $reason = $this->diagnose($connection, $platformSecret);
            if ($reason === null) {
                continue;
            }

            if (! $dryRun) {
                $this->markDisconnected($connection, $reason);
            }

            $rows[] = [
                'gym_id' => (int) $connection->gym_id,
                'gym_uuid' => (string) ($connection->gym?->uuid ?? ''),
                'gym_name' => (string) ($connection->gym?->name ?? 'Unknown gym'),
                'account_id' => trim((string) $connection->provider_account_id),
                'environment' => (string) $connection->environment,
                'reason' => $reason,
                'description' => $this->describeReason($reason),
            ];
        }

        return [
            'checked' => $connections->count(),
            'stale' => count($rows),
            'rows' => $rows,
        ];
    }

    /**
     * @return string|null  A reset reason, or null to leave the connection in place.
     */
    public function diagnose(GymPaymentConnection $connection, string $platformSecret = ''): ?string
    {
        if ((string) $connection->status !== 'connected') {
            return null;
        }

        $accountId = trim((string) $connection->provider_account_id);
        $accessToken = trim((string) $connection->access_token);

        $platformVerdict = ($platformSecret !== '' && $accountId !== '')
            ? $this->probeAccountWithPlatformSecret($platformSecret, $accountId)
            : self::VERDICT_UNKNOWN;

        if ($platformVerdict === self::VERDICT_OK) {
            return null;
        }

        $tokenVerdict = $accessToken !== ''
            ? $this->probeAccountWithAccessToken($accessToken)
            : self::VERDICT_UNKNOWN;

        if ($tokenVerdict === self::VERDICT_OK) {
            return null;
        }

        if ($platformVerdict === self::VERDICT_GONE) {
            return self::REASON_ACCOUNT_UNREACHABLE;
        }

        if ($tokenVerdict === self::VERDICT_GONE) {
            return self::REASON_TOKEN_REVOKED;
        }

        return null;
    }

    public function describeReason(?string $reason): string
    {
        return match ($reason) {
            self::REASON_ACCOUNT_UNREACHABLE => 'the current Stripe keys cannot see the connected account',
            self::REASON_TOKEN_REVOKED => 'Stripe rejected the stored access token',
            default => 'the Stripe Connect link could not be used',
        };
    }

    public function markDisconnected(GymPaymentConnection $connection, string $reason): void
    {
        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        $metadata['stale_reset'] = [
            'reason' => $reason,
            'reset_at' => now()->toIso8601String(),
            'account_id' => trim((string) $connection->provider_account_id) ?: null,
        ];

        $connection->forceFill([
            'status' => 'disconnected',
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'last_sync_at' => null,
            'metadata' => $metadata,
        ])->save();

        Log::warning('Reset stale Stripe Connect link for gym', [
            'gym_id' => (int) $connection->gym_id,
            'reason' => $reason,
            'account_id' => trim((string) $connection->provider_account_id) ?: null,
        ]);
    }

    /**
     * Ask Stripe for the connected account using the platform secret key.
     *
     * A 403 or a missing-resource error is a definite "not ours any more": connected
     * accounts stay readable by their platform for as long as the link exists. A 401
     * means the platform key itself is wrong, which proves nothing about this account.
     */
    private function probeAccountWithPlatformSecret(string $secret, string $accountId): string
    {
        try {
            $response = Http::acceptJson()
                ->timeout(12)
                ->withBasicAuth($secret, '')
                ->get('https://api.stripe.com/v1/accounts/' . urlencode($accountId));
        } catch (Throwable) {
            return self::VERDICT_UNKNOWN;
        }

        if ($response->ok()) {
            $returnedId = trim((string) $response->json('id', ''));

            return $returnedId === '' || hash_equals($accountId, $returnedId)
                ? self::VERDICT_OK
                : self::VERDICT_UNKNOWN;
        }

        if (in_array($response->status(), [403, 404], true)) {
            return self::VERDICT_GONE;
        }

        if (strtolower(trim((string) $response->json('error.code', ''))) === 'resource_missing') {
            return self::VERDICT_GONE;
        }

        return self::VERDICT_UNKNOWN;
    }

    /**
     * Ask Stripe who the stored OAuth access token belongs to. A 401 means the token
     * is revoked or belongs to a deleted sandbox, so the link can never bill again.
     */
    private function probeAccountWithAccessToken(string $accessToken): string
    {
        try {
            $response = Http::acceptJson()
                ->timeout(12)
                ->withToken($accessToken)
                ->get('https://api.stripe.com/v1/account');
        } catch (Throwable) {
            return self::VERDICT_UNKNOWN;
        }

        if ($response->ok()) {
            return self::VERDICT_OK;
        }

        return $response->status() === 401 ? self::VERDICT_GONE : self::VERDICT_UNKNOWN;
    }
}
