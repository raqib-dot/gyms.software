<?php

namespace App\Exceptions;

use Exception;

class PassException extends Exception
{
    public static function noValidPass(): self
    {
        return new self('No valid pass available.');
    }

    public static function passExhausted(): self
    {
        return new self('Pass has no remaining uses.');
    }

    public static function passExpired(): self
    {
        return new self('Pass has expired.');
    }

    public static function passInactive(): self
    {
        return new self('Pass is not active.');
    }

    public static function insufficientQuantity(int $requested, int $available): self
    {
        return new self("Insufficient pass quantity. Requested: {$requested}, Available: {$available}");
    }

    public static function wrongPassType(string $required, string $actual): self
    {
        return new self("Wrong pass type. Required: {$required}, Actual: {$actual}");
    }
}