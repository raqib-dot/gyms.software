<?php

namespace App\Exceptions;

use Exception;

class MembershipException extends Exception
{
    public static function dateOfBirthRequired(int $minAgeYears): self
    {
        return new self("Date of birth is required to start a membership (minimum age is {$minAgeYears}).", 400);
    }

    public static function memberTooYoung(int $minAgeYears): self
    {
        return new self("Minimum age to use the gym is {$minAgeYears}. Membership cannot be created for under-{$minAgeYears}s.", 400);
    }

    public static function alreadyHasActiveMembership(): self
    {
        return new self('User already has an active membership', 400);
    }

    public static function planNotAvailable(): self
    {
        return new self('This membership plan is not currently available', 400);
    }

    /**
     * Contracts and "always automatic" plans are charged without the member
     * present, so a gym that only takes cash cannot sell them.
     */
    public static function planNeedsCardOrDirectDebit(): self
    {
        return new self('This plan is paid by card or Direct Debit, and neither is connected for this gym yet. Connect Stripe or GoCardless in Settings > Integrations first.', 422);
    }

    /**
     * A plan the gym sells to women only cannot be given to a member recorded
     * as male, and the other way round. Where the gym has not recorded a
     * gender at all nothing is blocked, so this only fires on a real mismatch.
     */
    public static function planNotForMemberGender(string $audienceLabel): self
    {
        return new self("This plan is for {$audienceLabel}. Choose a different plan, or change the member's gender on their profile.", 400);
    }

    public static function cannotRenew(): self
    {
        return new self('This membership cannot be renewed', 400);
    }

    /**
     * The member's Direct Debit or saved card takes each period by itself and
     * they are not behind, so money taken at the till or the desk would pay
     * for a period twice (MembershipRenewalChargeService::automaticPaymentProvider).
     * Worded for the staff member taking the payment.
     */
    public static function paysAutomatically(?string $provider): self
    {
        return new self(
            $provider === 'stripe'
                ? 'Automatic card payments are active for this member.'
                : 'Direct Debit is active for this member.',
            422,
        );
    }

    public static function cannotPause(): self
    {
        return new self('This membership cannot be paused', 400);
    }

    public static function pauseTooLong(int $maxDays): self
    {
        return new self("Membership can only be paused for a maximum of {$maxDays} days", 400);
    }

    public static function notPaused(): self
    {
        return new self('Membership is not currently paused', 400);
    }

    public static function cannotCancel(): self
    {
        return new self('This membership cannot be cancelled', 400);
    }

    public static function notFound(): self
    {
        return new self('Membership not found', 404);
    }

    public static function alreadyCancelled(): self
    {
        return new self('Membership is already cancelled', 400);
    }

    public static function minTermNotMet(): self
    {
        return new self('Minimum term has not been met', 400);
    }
}