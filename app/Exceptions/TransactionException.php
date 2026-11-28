<?php

namespace App\Exceptions;

use Exception;

class TransactionException extends Exception
{
    public static function alreadyPaid(): self
    {
        return new self('Transaction has already been paid', 400);
    }

    public static function insufficientPayment(): self
    {
        return new self('Insufficient payment amount', 400);
    }

    public static function alreadyVoided(): self
    {
        return new self('Transaction has already been voided', 400);
    }

    public static function cannotVoidPaid(): self
    {
        return new self('Cannot void a paid transaction. Use refund instead.', 400);
    }

    public static function notPaidCannotRefund(): self
    {
        return new self('Cannot refund unpaid transaction', 400);
    }

    public static function insufficientStock(string $productName): self
    {
        return new self("Insufficient stock for: {$productName}", 400);
    }

    public static function notFound(): self
    {
        return new self('Transaction not found', 404);
    }

    public static function cannotModify(): self
    {
        return new self('This transaction cannot be modified', 400);
    }
}