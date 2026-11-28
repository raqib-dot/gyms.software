<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Support\Payments\StripeMinorUnits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Payout and chargeback figures read straight from Stripe, GoCardless and
 * PayPal.
 *
 * None of this is in our own tables — a payout is money the provider moves to
 * the gym's bank, and a chargeback starts at the card issuer — so the numbers
 * on the Billing & Payments page come from the provider APIs.
 *
 * Every call is wrapped: a provider that is slow, unreachable or refusing the
 * token leaves that one figure blank with a reason, and the rest of the page
 * still loads.
 */
class PaymentProviderInsightsService
{
    /** How long a provider read is reused before we ask again. */
    private const CACHE_MINUTES = 10;

    /** Seconds to wait on any one provider call. */
    private const TIMEOUT = 8;

    /** Rows to pull per list call. Providers cap this at 100 or 500. */
    private const PAGE_SIZE = 100;

    private const GOCARDLESS_VERSION = '2015-07-06';

    /**
     * Payouts and chargebacks for every provider this gym could be using.
     *
     * @param  int  $windowDays  how far back chargebacks are counted
     * @return array<string, mixed>
     */
    public function forGym(Gym $gym, int $windowDays = 30, bool $refresh = false): array
    {
        $key = sprintf('payment_provider_insights:%d:%d', (int) $gym->id, $windowDays);

        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($gym, $windowDays): array {
            $since = Carbon::now()->subDays(max(1, $windowDays));

            return [
                'stripe' => $this->stripe($gym, $since),
                'gocardless' => $this->goCardless($gym, $since),
                'paypal' => $this->payPal($gym, $since),
                'fetchedAt' => Carbon::now()->toIso8601String(),
            ];
        });
    }

    /**
     * Totals across every provider, for the cards that show one figure for the
     * whole gym. `null` means nothing could be read, which reads differently
     * from a real zero.
     *
     * @param  array<string, mixed>  $insights
     * @return array{pendingPayouts: ?float, chargebacks: ?int, providersRead: int, providersFailed: int}
     */
    public function totals(array $insights): array
    {
        $pending = null;
        $chargebacks = null;
        $read = 0;
        $failed = 0;

        foreach (['stripe', 'gocardless', 'paypal'] as $provider) {
            $row = $insights[$provider] ?? null;
            if (! is_array($row) || ! ($row['connected'] ?? false)) {
                continue;
            }

            if (($row['error'] ?? null) !== null) {
                $failed++;

                continue;
            }

            $read++;

            if (is_numeric($row['pendingPayouts'] ?? null)) {
                $pending = (float) $pending + (float) $row['pendingPayouts'];
            }

            if (is_numeric($row['chargebacks'] ?? null)) {
                $chargebacks = (int) $chargebacks + (int) $row['chargebacks'];
            }
        }

        return [
            'pendingPayouts' => $pending,
            'chargebacks' => $chargebacks,
            'providersRead' => $read,
            'providersFailed' => $failed,
        ];
    }

    // ── Stripe ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function stripe(Gym $gym, Carbon $since): array
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected');

        if (! $connection instanceof GymPaymentConnection) {
            return $this->notConnected();
        }

        $token = trim((string) ($connection->access_token ?? ''));
        $accountId = trim((string) ($connection->provider_account_id ?? ''));
        $platformSecret = trim((string) config('services.stripe.secret', ''));

        if ($token === '' && ($platformSecret === '' || $accountId === '')) {
            return $this->unreadable('Reconnect Stripe to read payouts.');
        }

        $payouts = $this->stripeGet($token, $platformSecret, $accountId, 'payouts', ['limit' => self::PAGE_SIZE]);
        if ($payouts === null) {
            return $this->unreadable('Stripe did not answer.');
        }

        $pending = 0.0;
        $lastPayoutAt = null;
        $currency = null;

        foreach ((array) ($payouts['data'] ?? []) as $payout) {
            $status = (string) ($payout['status'] ?? '');
            // Whole yen or won, not hundredths: see StripeMinorUnits.
            $amount = StripeMinorUnits::toAmount($payout['amount'] ?? 0, (string) ($payout['currency'] ?? ''));
            $currency ??= strtoupper((string) ($payout['currency'] ?? '')) ?: null;

            if (in_array($status, ['pending', 'in_transit'], true)) {
                $pending += $amount;

                continue;
            }

            if ($status === 'paid') {
                $arrived = $this->timestamp($payout['arrival_date'] ?? null);
                if ($arrived !== null && ($lastPayoutAt === null || $arrived->greaterThan($lastPayoutAt))) {
                    $lastPayoutAt = $arrived;
                }
            }
        }

        $disputes = $this->stripeGet($token, $platformSecret, $accountId, 'disputes', [
            'limit' => self::PAGE_SIZE,
            'created' => ['gte' => $since->getTimestamp()],
        ]);

        return [
            'connected' => true,
            'error' => null,
            'pendingPayouts' => round($pending, 2),
            'lastPayoutAt' => $lastPayoutAt?->toIso8601String(),
            'chargebacks' => $disputes === null ? null : count((array) ($disputes['data'] ?? [])),
            'currency' => $currency,
        ];
    }

    /**
     * Read from the connected account, preferring its own token and falling
     * back to the platform secret with the account header.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    private function stripeGet(
        string $token,
        string $platformSecret,
        string $accountId,
        string $resource,
        array $query,
    ): ?array {
        $url = 'https://api.stripe.com/v1/'.$resource;

        if ($token !== '') {
            $response = $this->tryHttp(fn () => Http::acceptJson()
                ->timeout(self::TIMEOUT)
                ->withToken($token)
                ->get($url, $query));

            if ($response !== null) {
                return $response;
            }
        }

        if ($platformSecret === '' || $accountId === '') {
            return null;
        }

        return $this->tryHttp(fn () => Http::acceptJson()
            ->timeout(self::TIMEOUT)
            ->withBasicAuth($platformSecret, '')
            ->withHeaders(['Stripe-Account' => $accountId])
            ->get($url, $query));
    }

    // ── GoCardless ──────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function goCardless(Gym $gym, Carbon $since): array
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'gocardless', 'connected');

        if (! $connection instanceof GymPaymentConnection) {
            return $this->notConnected();
        }

        $token = trim((string) ($connection->access_token ?? ''));
        if ($token === '') {
            return $this->unreadable('Reconnect GoCardless to read payouts.');
        }

        $base = (string) ($connection->environment === 'live'
            ? config('services.gocardless.api_base_live', 'https://api.gocardless.com')
            : config('services.gocardless.api_base_sandbox', 'https://api-sandbox.gocardless.com'));

        $payouts = $this->goCardlessGet($token, $base, 'payouts', ['limit' => self::PAGE_SIZE]);
        if ($payouts === null) {
            return $this->unreadable('GoCardless did not answer.');
        }

        $pending = 0.0;
        $lastPayoutAt = null;
        $currency = null;

        foreach ((array) ($payouts['payouts'] ?? []) as $payout) {
            $status = (string) ($payout['status'] ?? '');
            $amount = (float) ($payout['amount'] ?? 0) / 100;
            $currency ??= strtoupper((string) ($payout['currency'] ?? '')) ?: null;

            if ($status === 'pending') {
                $pending += $amount;

                continue;
            }

            if ($status === 'paid') {
                $arrived = $this->date($payout['arrival_date'] ?? null) ?? $this->date($payout['created_at'] ?? null);
                if ($arrived !== null && ($lastPayoutAt === null || $arrived->greaterThan($lastPayoutAt))) {
                    $lastPayoutAt = $arrived;
                }
            }
        }

        // GoCardless reports a chargeback as an event against the payment
        // rather than as its own resource.
        $chargebacks = $this->goCardlessGet($token, $base, 'events', [
            'resource_type' => 'payments',
            'action' => 'charged_back',
            'created_at[gte]' => $since->toIso8601ZuluString(),
            'limit' => self::PAGE_SIZE,
        ]);

        return [
            'connected' => true,
            'error' => null,
            'pendingPayouts' => round($pending, 2),
            'lastPayoutAt' => $lastPayoutAt?->toIso8601String(),
            'chargebacks' => $chargebacks === null ? null : count((array) ($chargebacks['events'] ?? [])),
            'currency' => $currency,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    private function goCardlessGet(string $token, string $base, string $resource, array $query): ?array
    {
        return $this->tryHttp(fn () => Http::acceptJson()
            ->timeout(self::TIMEOUT)
            ->withToken($token)
            ->withHeaders(['GoCardless-Version' => self::GOCARDLESS_VERSION])
            ->get(rtrim($base, '/').'/'.$resource, $query));
    }

    // ── PayPal ──────────────────────────────────────────────────────────────

    /**
     * PayPal has no payout list for a merchant's own settlements, so only the
     * dispute count comes back here. The card fills its payout row from the
     * gym's own payment records instead.
     *
     * @return array<string, mixed>
     */
    private function payPal(Gym $gym, Carbon $since): array
    {
        $clientId = trim((string) $gym->getSetting('integrations.paypal.client_id', ''));
        $secret = trim((string) $gym->getSetting('integrations.paypal.secret', ''));

        if ($clientId === '' || $secret === '') {
            return $this->notConnected();
        }

        $environment = strtolower(trim((string) $gym->getSetting('integrations.paypal.environment', 'sandbox'))) === 'live'
            ? 'live'
            : 'sandbox';

        $base = trim((string) ($environment === 'live'
            ? config('services.paypal.base_url_live', 'https://api-m.paypal.com')
            : config('services.paypal.base_url_sandbox', 'https://api-m.sandbox.paypal.com')));

        if ($base === '') {
            return $this->unreadable('No PayPal API address is configured for this mode.');
        }

        $token = $this->tryHttp(fn () => Http::asForm()
            ->acceptJson()
            ->timeout(self::TIMEOUT)
            ->withBasicAuth($clientId, $secret)
            ->post(rtrim($base, '/').'/v1/oauth2/token', ['grant_type' => 'client_credentials']));

        $accessToken = trim((string) ($token['access_token'] ?? ''));
        if ($accessToken === '') {
            return $this->unreadable('PayPal turned down the saved credentials.');
        }

        $disputes = $this->tryHttp(fn () => Http::acceptJson()
            ->timeout(self::TIMEOUT)
            ->withToken($accessToken)
            ->get(rtrim($base, '/').'/v1/customer/disputes', [
                'start_time' => $since->toIso8601ZuluString(),
                'page_size' => 50,
            ]));

        return [
            'connected' => true,
            'error' => null,
            'pendingPayouts' => null,
            'lastPayoutAt' => null,
            'chargebacks' => $disputes === null ? null : count((array) ($disputes['items'] ?? [])),
            'currency' => null,
        ];
    }

    // ── Shared ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function notConnected(): array
    {
        return [
            'connected' => false,
            'error' => null,
            'pendingPayouts' => null,
            'lastPayoutAt' => null,
            'chargebacks' => null,
            'currency' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unreadable(string $reason): array
    {
        return [
            'connected' => true,
            'error' => $reason,
            'pendingPayouts' => null,
            'lastPayoutAt' => null,
            'chargebacks' => null,
            'currency' => null,
        ];
    }

    /**
     * Run a provider call and hand back the decoded body, or null if anything
     * at all went wrong. A settings page is never worth a 500.
     *
     * @param  callable(): \Illuminate\Http\Client\Response  $call
     * @return array<string, mixed>|null
     */
    private function tryHttp(callable $call): ?array
    {
        try {
            $response = $call();
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->json();

        return is_array($body) ? $body : null;
    }

    private function timestamp(mixed $value): ?Carbon
    {
        return is_numeric($value) ? Carbon::createFromTimestamp((int) $value) : null;
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
