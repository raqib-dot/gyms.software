<?php

namespace App\Support;

final class CspNonce
{
    private ?string $value = null;

    public function value(): string
    {
        return $this->value ??= $this->generate();
    }

    public function renew(): string
    {
        return $this->value = $this->generate();
    }

    private function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
}
