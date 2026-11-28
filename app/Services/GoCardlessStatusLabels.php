<?php

namespace App\Services;

use App\Models\Payment;

/**
 * Human labels and badge tones for GoCardless's own statuses: mandates,
 * payments, refunds, instalment schedules and outbound payments.
 *
 * The staff GoCardless pages and the payment detail page all read from here,
 * so a status reads the same wherever it is shown.
 */
class GoCardlessStatusLabels
{
    /** Mandate statuses that mean "on its way but not live yet". */
    public const PENDING_MANDATE_STATUSES = [
        'created',
        'customer_approval_granted',
        'pending_customer_approval',
        'pending_submission',
        'submitted',
    ];

    /** Mandate statuses that stop collections for good; a new mandate is needed. */
    public const DEAD_MANDATE_STATUSES = [
        'cancelled',
        'failed',
        'expired',
        'blocked',
        'consumed',
    ];

    /** Mandates that can still carry new collections. */
    public const COLLECTABLE_MANDATE_STATUSES = ['active', 'pending_submission', 'submitted'];

    /** Subscriptions that collect nothing more. */
    public const ENDED_SUBSCRIPTION_STATUSES = ['cancelled', 'canceled', 'expired', 'finished'];

    private const MANDATE = [
        'created' => ['Created', 'muted'],
        'pending_customer_approval' => ['Awaiting member approval', 'muted'],
        'customer_approval_granted' => ['Approved by member', 'muted'],
        'pending_submission' => ['Pending submission', 'muted'],
        'submitted' => ['Submitted to the bank', 'muted'],
        'active' => ['Active', 'good'],
        'suspended_by_payer' => ['Suspended by payer', 'warn'],
        'cancelled' => ['Cancelled', 'bad'],
        'failed' => ['Failed', 'bad'],
        'expired' => ['Expired', 'bad'],
        'blocked' => ['Blocked', 'bad'],
        'consumed' => ['Used up', 'muted'],
        'replaced' => ['Replaced', 'muted'],
    ];

    private const PAYMENT = [
        'pending_customer_approval' => ['Awaiting member approval', 'warn'],
        'customer_approval_denied' => ['Member declined', 'bad'],
        'pending_submission' => ['Pending submission', 'muted'],
        'submitted' => ['Submitted to the bank', 'info'],
        'confirmed' => ['Confirmed', 'good'],
        'paid_out' => ['Paid out', 'good'],
        'failed' => ['Failed', 'bad'],
        'charged_back' => ['Charged back', 'bad'],
        'cancelled' => ['Cancelled', 'muted'],
        'resubmission_requested' => ['Resubmission requested', 'warn'],
    ];

    private const REFUND = [
        'created' => ['Created', 'muted'],
        'pending_submission' => ['Pending submission', 'muted'],
        'submitted' => ['Submitted to the bank', 'info'],
        'paid' => ['Paid', 'good'],
        'refund_settled' => ['Settled', 'good'],
        'failed' => ['Failed', 'bad'],
        'funds_returned' => ['Funds returned', 'bad'],
        'cancelled' => ['Cancelled', 'muted'],
    ];

    private const INSTALMENT_SCHEDULE = [
        'pending' => ['Pending', 'muted'],
        'active' => ['Active', 'good'],
        'creation_failed' => ['Creation failed', 'bad'],
        'completed' => ['Completed', 'good'],
        'cancelled' => ['Cancelled', 'muted'],
        'errored' => ['Errored', 'bad'],
    ];

    private const OUTBOUND_PAYMENT = [
        'created' => ['Created', 'muted'],
        'verifying' => ['Verifying', 'muted'],
        'pending_approval' => ['Awaiting approval', 'warn'],
        'approved' => ['Approved', 'info'],
        'scheduled' => ['Scheduled', 'info'],
        'executing' => ['Sending', 'info'],
        'executed' => ['Sent', 'good'],
        'cancelled' => ['Cancelled', 'muted'],
        'failed' => ['Failed', 'bad'],
    ];

    /**
     * Mandate badge. A mandate that can no longer collect always wins; after
     * that a follow-up flag on the profile takes over from the plain status.
     *
     * @return array{label: string, tone: string}
     */
    public static function mandate(?string $status, bool $actionRequired = false): array
    {
        $status = self::normalize($status);

        if (in_array($status, self::DEAD_MANDATE_STATUSES, true) || $status === 'suspended_by_payer') {
            return self::badge(self::MANDATE, $status);
        }
        if ($actionRequired) {
            return ['label' => 'Action needed', 'tone' => 'warn'];
        }

        return self::badge(self::MANDATE, $status);
    }

    /**
     * GoCardless's own payment status for a payment row, or null when the
     * webhook has not reported one yet.
     *
     * @return array{key: string, label: string, tone: string}|null
     */
    public static function payment(Payment $payment): ?array
    {
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];

        if ((bool) ($metadata['success_plus_retry_pending'] ?? false)) {
            return ['key' => 'success_plus_retry', 'label' => 'Retrying with Success+', 'tone' => 'warn'];
        }

        $status = self::normalize((string) ($metadata['gocardless_status'] ?? ''));
        if ($status === '') {
            return null;
        }

        return ['key' => $status] + self::badge(self::PAYMENT, $status);
    }

    /**
     * @return array{label: string, tone: string}
     */
    public static function refund(?string $status): array
    {
        return self::badge(self::REFUND, self::normalize($status));
    }

    /**
     * @return array{label: string, tone: string}
     */
    public static function instalmentSchedule(?string $status): array
    {
        return self::badge(self::INSTALMENT_SCHEDULE, self::normalize($status));
    }

    /**
     * @return array{label: string, tone: string}
     */
    public static function outboundPayment(?string $status): array
    {
        return self::badge(self::OUTBOUND_PAYMENT, self::normalize($status));
    }

    private static function normalize(?string $status): string
    {
        return strtolower(trim((string) $status));
    }

    /**
     * @param array<string, array{0: string, 1: string}> $map
     * @return array{label: string, tone: string}
     */
    private static function badge(array $map, string $status): array
    {
        if (isset($map[$status])) {
            return ['label' => $map[$status][0], 'tone' => $map[$status][1]];
        }

        return [
            'label' => $status !== '' ? ucfirst(str_replace('_', ' ', $status)) : 'Not set',
            'tone' => 'muted',
        ];
    }
}
