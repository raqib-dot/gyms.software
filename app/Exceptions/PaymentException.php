<?php

namespace App\Exceptions;

use Exception;

class PaymentException extends Exception
{
    public static function unsupportedMethod(string $method): self
    {
        return new self("Unsupported payment method: {$method}", 400);
    }

    public static function noMandate(): self
    {
        return new self('No Direct Debit mandate set up', 400);
    }

    public static function mandateSetupFailed(string $reason): self
    {
        return new self("Mandate setup failed: {$reason}", 400);
    }

    public static function paymentCreationFailed(string $reason): self
    {
        return new self("Payment creation failed: {$reason}", 400);
    }

    public static function noPaymentToRefund(): self
    {
        return new self('No successful payment found to refund', 400);
    }

    public static function cannotRefund(): self
    {
        return new self('This payment cannot be refunded', 400);
    }

    public static function refundExceedsPayment(): self
    {
        return new self('Refund amount exceeds payment amount', 400);
    }

    public static function refundFailed(string $reason): self
    {
        return new self("Refund failed: {$reason}", 400);
    }

    public static function collectionFailed(string $reason): self
    {
        return new self("Payment collection failed: {$reason}", 400);
    }

    public static function retryFailed(string $reason): self
    {
        return new self("Payment retry failed: {$reason}", 400);
    }

    public static function statusCheckFailed(string $reason): self
    {
        return new self("Status check failed: {$reason}", 500);
    }

    public static function balanceCheckFailed(string $reason): self
    {
        return new self("Balance check failed: {$reason}", 500);
    }

    public static function paymentRequestFailed(string $reason): self
    {
        return new self("Payment request failed: {$reason}", 400);
    }
}