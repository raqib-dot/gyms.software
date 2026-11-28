<?php

namespace App\Rules;

use App\Services\TurnstileTargetPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class AllowedTurnstileRelayUrl implements ValidationRule
{
    public function __construct(private readonly TurnstileTargetPolicy $policy) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || trim((string) $value) === '') {
            return;
        }

        try {
            $this->policy->relayUrl((string) $value, '/unlock');
        } catch (InvalidArgumentException) {
            $fail('The relay gateway URL is not approved for this server.');
        }
    }
}
