<?php

namespace App\Exceptions;

use Exception;

class BiometricException extends Exception
{
    public static function enrollmentFailed(string $reason): self
    {
        return new self("Fingerprint enrollment failed: {$reason}", 400);
    }

    public static function notEnrolled(): self
    {
        return new self('User does not have fingerprint enrolled', 400);
    }

    public static function invalidData(string $reason): self
    {
        return new self("Invalid fingerprint data: {$reason}", 400);
    }

    public static function apiError(string $message, int $statusCode): self
    {
        return new self("Biometric API error: {$message}", $statusCode);
    }

    public static function scannerNotConnected(): self
    {
        return new self('Fingerprint scanner is not connected', 503);
    }

    public static function captureTimeout(): self
    {
        return new self('Fingerprint capture timed out', 408);
    }

    public static function lowQuality(): self
    {
        return new self('Fingerprint quality too low. Please try again.', 400);
    }

    public static function duplicateEnrollment(): self
    {
        return new self('This fingerprint is already enrolled to another member. Please ask staff to delete the existing enrollment before enrolling again.', 409);
    }

    public static function ambiguousMatch(): self
    {
        return new self('Fingerprint matches multiple members. Please ask staff to delete duplicate enrollments and re-enroll.', 409);
    }

    public static function mixedFingerEnrollment(int $scanNumber, float $score, float $required): self
    {
        return new self(
            sprintf(
                'Scan %d does not match scan 1 (score %.2f, required %.2f). Please use the same finger for all 3 scans.',
                $scanNumber,
                $score,
                $required
            ),
            422
        );
    }
}