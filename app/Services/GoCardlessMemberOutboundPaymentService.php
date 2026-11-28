<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * "Send money" to a member: a GoCardless Outbound Payment from the gym's
 * account to the bank account behind the member's Direct Debit mandate.
 *
 * Each payment is kept on the billing profile's metadata under
 * `outbound_payments`, keyed by the GoCardless outbound payment id. The
 * webhook moves its status on as GoCardless reports it. GoCardless may hold
 * a new payment at `pending_approval` until someone approves it in the
 * GoCardless dashboard.
 */
class GoCardlessMemberOutboundPaymentService
{
    public const MAX_REFERENCE_LENGTH = 18;

    /** Outbound payments go out by Faster Payments, which is pounds only. */
    public const CURRENCY = 'GBP';

    /** Mandate schemes whose bank account can take a Faster Payment. */
    private const UK_MANDATE_SCHEMES = ['bacs', 'faster_payments'];

    /** Outbound payments GoCardless will still let us cancel. */
    private const CANCELLABLE_STATUSES = ['created', 'verifying', 'pending_approval', 'scheduled'];

    public function __construct(
        private readonly GoCardlessClientFactory $clientFactory,
        private readonly GoCardlessAdvancedFeaturesService $advancedFeatures,
        private readonly GoCardlessService $goCardless,
    ) {}

    public function isEnabled(): bool
    {
        return $this->advancedFeatures->isOutboundPaymentsEnabled();
    }

    /**
     * Why a gym in the given currency cannot send money, or null when it can.
     * Staff type the amount under the gym's currency symbol, and the payment
     * always leaves in pounds, so at a EUR gym "50" went out as 50 pounds.
     */
    public static function blockedReasonForCurrency(?string $gymCurrency): ?string
    {
        $currency = strtoupper(trim((string) $gymCurrency)) ?: self::CURRENCY;

        return $currency === self::CURRENCY
            ? null
            : "Send money only pays in pounds (GBP), and your gym's currency is ".$currency.'.';
    }

    /**
     * @return array<string, mixed> The stored outbound payment entry.
     */
    public function send(
        MemberBillingProfile $profile,
        float $amount,
        string $description,
        ?string $reference,
        User $by,
    ): array {
        if (! $this->isEnabled()) {
            throw new RuntimeException('Sending money to members is not switched on for this platform.');
        }

        $description = trim($description);
        $reference = trim((string) $reference);
        $amountMinor = (int) round($amount * 100);

        if ($amountMinor < 1) {
            throw new RuntimeException('Enter an amount above zero.');
        }
        if ($description === '') {
            throw new RuntimeException('Give a description. It is kept with the payment.');
        }
        if (mb_strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            throw new RuntimeException('The bank reference can be at most '.self::MAX_REFERENCE_LENGTH.' characters.');
        }

        $gym = Gym::query()->find((int) $profile->gym_id);
        if ($gym === null) {
            throw new RuntimeException('This gym could not be found.');
        }

        $blockedReason = self::blockedReasonForCurrency($gym->currency);
        if ($blockedReason !== null) {
            throw new RuntimeException($blockedReason." Nothing was sent. If your gym's currency is wrong, change it in Settings and try again.");
        }

        $bankAccountId = $this->customerBankAccountId($profile);

        try {
            $outbound = $this->goCardless->createOutboundPayment($gym, $amountMinor, $description, $bankAccountId, [
                'reference' => $reference,
                // A double-click on the same payment the same day sends it once.
                'idempotency_key' => 'outbound:' . hash('sha256', implode('|', [$profile->id, $amountMinor, $description, $reference, now()->toDateString()])),
                'metadata' => [
                    'gym_id' => (string) $profile->gym_id,
                    'profile_id' => (string) $profile->id,
                    'created_by' => (string) $by->id,
                ],
            ]);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless outbound payment to member failed', [
                'profile_id' => $profile->id,
                'gym_id' => $profile->gym_id,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException('GoCardless rejected the payment: '.$exception->getMessage());
        }

        $outboundId = trim((string) ($outbound['id'] ?? ''));
        if ($outboundId === '') {
            throw new RuntimeException('GoCardless did not return an outbound payment id.');
        }

        $now = now()->toIso8601String();
        $entry = [
            'id' => $outboundId,
            'status' => trim((string) ($outbound['status'] ?? '')) ?: 'pending_approval',
            'amount_minor' => $amountMinor,
            'currency' => strtoupper(trim((string) ($outbound['currency'] ?? ''))) ?: 'GBP',
            'description' => $description,
            'reference' => $reference !== '' ? $reference : null,
            'created_at' => $now,
            'updated_at' => $now,
            'created_by_user_id' => (int) $by->id,
            'created_by_name' => (string) $by->name,
            'status_reason' => null,
        ];

        $profile->refresh();
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata['outbound_payments'][$outboundId] = $entry;
        $profile->forceFill(['metadata' => $metadata])->save();

        return $entry;
    }

    /**
     * @return array<string, mixed> The updated outbound payment entry.
     */
    public function cancel(MemberBillingProfile $profile, string $outboundPaymentId): array
    {
        $outboundPaymentId = trim($outboundPaymentId);
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $entry = $metadata['outbound_payments'][$outboundPaymentId] ?? null;

        if (! is_array($entry)) {
            throw new RuntimeException('That payment does not belong to this member.');
        }
        if (! self::isCancellable($entry)) {
            throw new RuntimeException('This payment is already on its way and cannot be cancelled.');
        }

        $gym = Gym::query()->find((int) $profile->gym_id);
        if ($gym === null) {
            throw new RuntimeException('This gym could not be found.');
        }

        try {
            $outbound = $this->goCardless->cancelOutboundPayment($gym, $outboundPaymentId);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless outbound payment could not be cancelled', [
                'profile_id' => $profile->id,
                'outbound_payment_id' => $outboundPaymentId,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException('GoCardless rejected the cancellation: '.$exception->getMessage());
        }

        $profile->refresh();
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $entry = array_merge($metadata['outbound_payments'][$outboundPaymentId] ?? $entry, [
            'status' => trim((string) ($outbound['status'] ?? '')) ?: 'cancelled',
            'updated_at' => now()->toIso8601String(),
        ]);
        $metadata['outbound_payments'][$outboundPaymentId] = $entry;
        $profile->forceFill(['metadata' => $metadata])->save();

        return $entry;
    }

    public static function isCancellable(array $entry): bool
    {
        return in_array((string) ($entry['status'] ?? ''), self::CANCELLABLE_STATUSES, true);
    }

    /**
     * The bank account the member pays from, read off their mandate.
     */
    private function customerBankAccountId(MemberBillingProfile $profile): string
    {
        $mandateId = trim((string) $profile->provider_mandate_id);
        if ($mandateId === '') {
            throw new RuntimeException('This member does not have a GoCardless mandate, so there is no bank account to pay.');
        }

        $connection = GymPaymentConnection::findForGym((int) $profile->gym_id, 'gocardless', 'connected', latest: true);
        if ($connection === null) {
            throw new RuntimeException('This gym does not have a connected GoCardless account.');
        }

        try {
            $mandate = $this->clientFactory->makeForConnection($connection)->mandates()->get($mandateId);
        } catch (\Throwable $exception) {
            throw new RuntimeException('The member\'s mandate could not be read from GoCardless: '.$exception->getMessage());
        }

        // A Faster Payment cannot reach an account outside the UK. A mandate
        // with no scheme on it is let through for GoCardless to judge.
        $scheme = strtolower(trim((string) data_get($mandate, 'scheme', '')));
        if ($scheme !== '' && ! in_array($scheme, self::UK_MANDATE_SCHEMES, true)) {
            throw new RuntimeException("Send money only pays into UK bank accounts, and this member's Direct Debit is not a UK Direct Debit. Nothing was sent.");
        }

        $bankAccountId = trim((string) data_get($mandate, 'links.customer_bank_account', ''));
        if ($bankAccountId === '') {
            throw new RuntimeException('GoCardless has no bank account on this member\'s mandate.');
        }

        return $bankAccountId;
    }
}
