<?php

namespace App\Exceptions;

/**
 * GoCardless or Stripe could not be reached, or would not do what we asked,
 * so a membership change that depends on it was not made.
 *
 * It is a MembershipException so staff screens show the message as before.
 * It is its own class because the nightly run treats it differently from a
 * plan that can no longer be sold: this one is tried again the next night.
 */
class ProviderSubscriptionException extends MembershipException
{
    /** GoCardless or Stripe would not stop the subscription, or could not be reached. */
    public const REASON_PROVIDER = 'provider';

    /**
     * The member's Stripe subscription has no card we can keep to charge
     * instead. Everything is connected: the member has to add a card.
     */
    public const REASON_NO_CARD = 'no_card';

    public string $reason = self::REASON_PROVIDER;

    public static function noCardToKeep(string $message): self
    {
        $exception = new self($message, 422);
        $exception->reason = self::REASON_NO_CARD;

        return $exception;
    }
}
