<?php

namespace App\Support;

use App\Models\Gym;

class TenantHostContext
{
    public function __construct(
        public readonly string $host,
        public readonly string $kind,
        public readonly ?Gym $gym = null,
        public readonly ?string $canonicalHost = null,
    ) {}

    public static function master(string $host): self
    {
        return new self($host, 'master', null, $host);
    }

    public static function tenant(string $host, Gym $gym, string $canonicalHost): self
    {
        return new self($host, 'tenant', $gym, strtolower($canonicalHost));
    }

    public static function unknown(string $host): self
    {
        return new self($host, 'unknown');
    }

    public function isMasterHost(): bool
    {
        return $this->kind === 'master';
    }

    public function isTenantHost(): bool
    {
        return $this->kind === 'tenant' && $this->gym !== null;
    }

    public function isUnknownHost(): bool
    {
        return $this->kind === 'unknown';
    }

    public function requiresCanonicalRedirect(): bool
    {
        return $this->isTenantHost()
            && is_string($this->canonicalHost)
            && $this->canonicalHost !== ''
            && strcasecmp($this->host, $this->canonicalHost) !== 0;
    }
}
