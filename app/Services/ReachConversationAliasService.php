<?php

namespace App\Services;

use App\Models\ReachConversation;
use Illuminate\Support\Str;

class ReachConversationAliasService
{
    public const MODE_OFF = 'off';
    public const MODE_REPLY_SUBDOMAIN = 'reply_subdomain';
    public const MODE_CATCH_ALL_DOMAIN = 'catch_all_domain';

    public function replySubdomainForDomain(string $domain): string
    {
        return 'reply.' . strtolower(trim($domain, '.'));
    }

    public function conversationAliasEmail(ReachConversation $conversation): ?string
    {
        $localPart = trim((string) ($conversation->alias_local_part ?? ''));
        $domain = strtolower(trim((string) ($conversation->inbound_domain ?? '')));

        if ($localPart === '' || $domain === '') {
            return null;
        }

        return $localPart . '@' . $domain;
    }

    public function generateLocalPart(): string
    {
        return 'c-' . $this->generateToken();
    }

    public function generateToken(): string
    {
        $raw = random_bytes(16);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function normalizeInboundMode(?string $mode): string
    {
        $mode = trim((string) $mode);

        return match ($mode) {
            self::MODE_REPLY_SUBDOMAIN,
            self::MODE_CATCH_ALL_DOMAIN => $mode,
            default => self::MODE_OFF,
        };
    }
}
