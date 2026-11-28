<?php

namespace App\Exceptions;

use Exception;

class CheckInException extends Exception
{
    protected ?int $userId = null;
    protected array $context = [];

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, ?int $userId = null, array $context = [])
    {
        parent::__construct($message, $code, $previous);
        $this->userId = $userId;
        $this->context = $context;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getContext(): array
    {
        return $this->context;
    }

    public static function invalidPin(): self
    {
        return new self('Invalid PIN code', 400);
    }

    public static function fingerprintNotRecognized(): self
    {
        return new self('Fingerprint not recognized', 401);
    }

    public static function fingerprintUnclear(?float $matchScore = null, ?float $threshold = null): self
    {
        return new self('Finger not clear, please place it flat again.', 422, null, null, [
            'failure_reason' => 'fingerprint_unclear',
            'fingerprint_retryable' => true,
            'match_score' => $matchScore,
            'threshold' => $threshold,
        ]);
    }

    public static function fingerprintAmbiguous(): self
    {
        return new self('Fingerprint matches multiple members. Please ask staff to delete duplicate enrollments and re-enroll.', 409);
    }

    public static function fingerprintServiceOffline(): self
    {
        return new self('Fingerprint service is offline. Please ask staff to restart the kiosk fingerprint service.', 503);
    }

    public static function invalidQrCode(): self
    {
        return new self('Invalid QR code', 401);
    }

    public static function invalidRfidCard(): self
    {
        // Carry the reason explicitly: the message uses British spelling, so
        // the message-sniffing fallback would file this as 'unknown_error'.
        return new self('Card not recognised. Please see staff for assistance.', 400, null, null, [
            'failure_reason' => 'invalid_rfid_card',
        ]);
    }

    public static function memberNotFound(): self
    {
        return new self('Member not found', 404);
    }

    /**
     * The front desk has put this member on hold from the monitoring station.
     * They stay stopped at the kiosks until staff clear it.
     */
    public static function heldAtDesk(?int $userId = null, string $message = 'Please see the front desk before you sign in.'): self
    {
        return new self($message, 403, null, $userId, [
            'failure_reason' => 'held_at_desk',
        ]);
    }

    /**
     * The member already has a visit open. A PIN can be handed to somebody
     * else, so a second entry on one is how an unpaid guest gets through the
     * barrier; reception clears it from the monitoring station once they have
     * seen who is actually at the door.
     */
    public static function alreadySignedIn(?int $userId = null): self
    {
        return new self('You are already signed in. Please see reception.', 403, null, $userId, [
            'failure_reason' => 'passback_denied',
        ]);
    }

    /**
     * $message replaces the usual wording for $reason. The reason then travels
     * with the exception, because the kiosk would otherwise guess it back
     * from the words (KioskController::mapExceptionToReason).
     */
    public static function membershipInvalid(string $reason, ?int $userId = null, ?string $message = null): self
    {
        $messages = [
            'no_membership' => 'No active membership found',
            'awaiting_reception_payment' => 'You are yet to complete your payment at reception.',
            'membership_unpaid' => 'Your membership payment is pending. Complete payment to continue.',
            'membership_overdue' => 'Your membership payment is overdue. Please renew to continue.',
            'payment_failed' => 'Your last membership payment did not go through. Please pay to carry on.',
            'membership_expired' => 'Membership Expired',
            'membership_paused' => 'Your membership is currently paused',
            'membership_not_started' => 'Your membership has not started yet. Please see reception.',
            'access_restricted' => 'Access is restricted at this time',
            'already_checked_in' => 'You are already checked in',
            'visit_limit_reached' => 'You have reached your visit limit',
            'linked_gym_not_allowed' => 'This membership is not valid at this gym',
        ];

        // A missed payment has its own kiosk flow (pay now, owner alert), so
        // the reason travels with the exception rather than being guessed
        // back from the wording.
        $context = $reason === 'payment_failed' || $message !== null ? ['failure_reason' => $reason] : [];

        return new self($message ?? $messages[$reason] ?? 'Membership invalid', 400, null, $userId, $context);
    }

    public static function gymAtCapacity(): self
    {
        return new self('The gym is currently at capacity', 503);
    }

    public static function alreadyCheckedOut(): self
    {
        return new self('Already checked out', 400);
    }

    public static function guestsNotAllowed(): self
    {
        return new self('Guest check-ins are not allowed', 403);
    }

    public static function guestLimitExceeded(): self
    {
        return new self('Guest limit exceeded for today', 403);
    }

    public static function noBookingFound(): self
    {
        return new self('No booking found for this class', 404);
    }

    public static function outsideCheckInWindow(): self
    {
        return new self('Check-in is not available at this time', 400);
    }
}
