<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A member (or a membership) was about to be deleted while their Direct Debit
 * or card subscription could not be stopped at GoCardless or Stripe.
 *
 * Deleting hides the member from every staff screen, so a subscription left
 * running would keep charging someone the gym can no longer see or cancel.
 * The delete is refused instead and the message tells staff what to do.
 *
 * When the gym is no longer connected to the provider, or the subscription
 * is not in the account connected now, staff cancel it in their own
 * GoCardless or Stripe account and support marks it stopped here with
 * `php artisan members:mark-billing-stopped`.
 *
 * $earlierStop is true when another of the member's subscriptions was
 * already stopped in the same delete, so staff are not told nothing changed.
 */
class MemberBillingStillActiveException extends RuntimeException
{
    private string $problem = '';

    private string $provider = '';

    private bool $earlierStop = false;

    /** The subscription can only be marked stopped by support, see forSoftwareAdmin(). */
    private bool $needsSupport = false;

    public static function goCardless(bool $earlierStop = false): self
    {
        return self::build(
            "We could not stop this member's Direct Debit with GoCardless",
            $earlierStop,
            'GoCardless',
            false,
            'Check GoCardless is still connected in Settings and try again. '
            .'If it keeps failing, cancel the Direct Debit in your GoCardless account, then try again.'
        );
    }

    public static function goCardlessNotConnected(bool $earlierStop = false): self
    {
        return self::build(
            "GoCardless is not connected, so we could not stop this member's Direct Debit",
            $earlierStop,
            'GoCardless',
            true,
            'Reconnect GoCardless in Settings and try again. '
            .'Or cancel the Direct Debit in your GoCardless account and ask our support team to finish the delete.'
        );
    }

    public static function goCardlessNotFound(bool $earlierStop = false): self
    {
        return self::build(
            "We could not find this member's Direct Debit in the GoCardless account connected now",
            $earlierStop,
            'GoCardless',
            true,
            'It may have been set up in a different GoCardless account. '
            .'Cancel it in that account, then ask our support team to finish the delete.'
        );
    }

    public static function stripe(bool $earlierStop = false): self
    {
        return self::build(
            "We could not stop this member's card payments with Stripe",
            $earlierStop,
            'Stripe',
            false,
            'Check Stripe is still connected in Settings and try again. '
            .'If it keeps failing, cancel the subscription in your Stripe account, then try again.'
        );
    }

    public static function stripeNotConnected(bool $earlierStop = false): self
    {
        return self::build(
            "Stripe is not connected, so we could not stop this member's card payments",
            $earlierStop,
            'Stripe',
            true,
            'Reconnect Stripe in Settings and try again. '
            .'Or cancel the subscription in your Stripe account and ask our support team to finish the delete.'
        );
    }

    public static function stripeNotFound(bool $earlierStop = false): self
    {
        return self::build(
            "We could not find this member's card subscription in the Stripe account connected now",
            $earlierStop,
            'Stripe',
            true,
            'It may have been set up in a different Stripe account. '
            .'Cancel it in that account, then ask our support team to finish the delete.'
        );
    }

    /**
     * The same refusal for a software admin. The gym's message sends staff to
     * their Settings and to our support team, and the admin is that support
     * team, so this says what support does instead.
     */
    public function forSoftwareAdmin(int $userId): string
    {
        if ($this->problem === '') {
            return $this->getMessage();
        }

        $nextSteps = $this->needsSupport
            ? "Once the gym has cancelled it in their {$this->provider} account, run "
                ."php artisan members:mark-billing-stopped {$userId} on the gym's node to mark it stopped, then delete again."
            : "Try again in a few minutes. If it keeps failing, ask the gym to cancel it in their {$this->provider} account, then delete again.";

        return self::compose($this->problem, $this->earlierStop, $nextSteps);
    }

    private static function build(string $problem, bool $earlierStop, string $provider, bool $needsSupport, string $nextSteps): self
    {
        $exception = new self(self::compose($problem, $earlierStop, $nextSteps));
        $exception->problem = $problem;
        $exception->provider = $provider;
        $exception->earlierStop = $earlierStop;
        $exception->needsSupport = $needsSupport;

        return $exception;
    }

    private static function compose(string $problem, bool $earlierStop, string $nextSteps): string
    {
        if (! $earlierStop) {
            return $problem.'. Nothing was deleted. '.$nextSteps;
        }

        return $problem.'. The member was not deleted, but some of their other payments were already stopped. '
            .'Check their billing before you try again. '.$nextSteps;
    }
}
