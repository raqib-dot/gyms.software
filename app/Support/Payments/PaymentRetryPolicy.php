<?php

namespace App\Support\Payments;

use App\Models\Gym;
use App\Support\Settings\GymBillingOptions;

/**
 * How many times a failed payment is tried again, and how far apart.
 *
 * The gym owner sets this on Settings → Billing & Payments; this is where the
 * payment code reads it back. A gym with nothing saved keeps the behaviour the
 * app had before the setting existed: three attempts, widening gaps.
 */
class PaymentRetryPolicy
{
    /** What a gym gets before anyone has chosen a rule. */
    public const FALLBACK_ATTEMPTS = 3;

    private const FALLBACK_DAYS = 6;

    public function __construct(
        public readonly int $attempts,
        public readonly int $days,
        public readonly bool $directDebitRetries,
    ) {}

    public static function forGym(?Gym $gym): self
    {
        if (! $gym instanceof Gym) {
            return new self(self::FALLBACK_ATTEMPTS, self::FALLBACK_DAYS, true);
        }

        $key = $gym->getSetting('payments.billing.retry_rule');
        $rule = is_string($key) && $key !== ''
            ? GymBillingOptions::retryRule($key)
            : ['attempts' => self::FALLBACK_ATTEMPTS, 'days' => self::FALLBACK_DAYS];

        return new self(
            max(1, (int) $rule['attempts']),
            max(0, (int) $rule['days']),
            (bool) $gym->getSetting('payments.direct_debit.retry_failed', true),
        );
    }

    /**
     * How many retries are allowed after the first attempt.
     */
    public function maxRetries(): int
    {
        return max(0, $this->attempts - 1);
    }

    /**
     * Whether this payment method may be tried again at all. Direct Debit has
     * its own switch, because a bounced Debit costs the gym a fee.
     */
    public function allows(?string $paymentMethod): bool
    {
        if ($this->maxRetries() === 0) {
            return false;
        }

        return $paymentMethod !== 'direct_debit' || $this->directDebitRetries;
    }

    /**
     * When the next attempt is due, counting from now. Retries are spread
     * evenly across the window the owner chose.
     *
     * @param  int  $retryCount  how many attempts have already been made
     */
    public function daysUntilNextAttempt(int $retryCount): ?int
    {
        if ($retryCount >= $this->attempts) {
            return null;
        }

        $gaps = $this->maxRetries();

        return $gaps === 0 ? null : max(1, (int) round($this->days / $gaps));
    }
}
