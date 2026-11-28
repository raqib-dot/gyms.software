<?php

namespace App\Support;

use Traversable;

final class ReachMailWorkspacePayload
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function make(array $input): array
    {
        $conversationPayload = is_array($input['conversationPayload'] ?? null)
            ? $input['conversationPayload']
            : [];
        $compose = self::normalizeCompose(is_array($input['compose'] ?? null) ? $input['compose'] : []);
        $routes = is_array($input['routes'] ?? null) ? $input['routes'] : [];
        $api = is_array($input['api'] ?? null) ? $input['api'] : [];
        $scope = (string) ($input['scope'] ?? ($conversationPayload['scope'] ?? 'admin'));
        $apiPrefix = $scope === 'gym' ? '/api/reach' : '/api/admin';

        return [
            'mode' => self::normalizeMode((string) ($input['mode'] ?? 'inbox')),
            'scope' => $scope,
            'csrfToken' => (string) ($input['csrfToken'] ?? ''),
            'routes' => [
                'conversations' => $routes['conversations']
                    ?? ($conversationPayload['routes']['index'] ?? null),
                'compose' => $routes['compose']
                    ?? ($compose['routes']['send'] ?? null),
            ],
            'api' => [
                'conversations' => $api['conversations'] ?? $apiPrefix.'/conversations',
                'folders' => $api['folders'] ?? $apiPrefix.'/conversation-folders',
                'send' => $api['send'] ?? $apiPrefix.'/conversations/send',
                'drafts' => $api['drafts'] ?? $apiPrefix.'/conversations/drafts',
            ],
            'conversation' => self::normalizeConversationPayload($conversationPayload),
            'compose' => $compose,
        ];
    }

    private static function normalizeMode(string $mode): string
    {
        return in_array($mode, ['inbox', 'sent', 'junk', 'compose'], true) ? $mode : 'inbox';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function normalizeConversationPayload(array $payload): array
    {
        return [
            'scope' => (string) ($payload['scope'] ?? 'admin'),
            'folder' => (string) ($payload['folder'] ?? 'inbox'),
            'search' => (string) ($payload['search'] ?? ''),
            'selectedConversationId' => $payload['selectedConversationId'] ?? null,
            'replySubject' => $payload['replySubject'] ?? null,
            'replyFromEmail' => $payload['replyFromEmail'] ?? null,
            'showAdminColumns' => (bool) ($payload['showAdminColumns'] ?? false),
            'routes' => is_array($payload['routes'] ?? null) ? $payload['routes'] : [],
            'conversations' => is_array($payload['conversations'] ?? null) ? $payload['conversations'] : [],
            'selectedConversation' => $payload['selectedConversation'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalizeCompose(array $input): array
    {
        $routes = is_array($input['routes'] ?? null) ? $input['routes'] : [];
        $old = is_array($input['old'] ?? null) ? $input['old'] : [];
        $settings = is_array($input['settings'] ?? null) ? $input['settings'] : [];

        return [
            'routes' => [
                'send' => $routes['send'] ?? null,
                'search' => $routes['search'] ?? null,
                'templates' => $routes['templates'] ?? null,
            ],
            'templates' => self::normalizeTemplates($input['templates'] ?? []),
            'old' => [
                'subject' => (string) ($old['subject'] ?? ''),
                'body' => (string) ($old['body'] ?? ''),
                'recipientIds' => self::normalizeRecipientIds($old['recipientIds'] ?? $old['recipient_ids'] ?? []),
            ],
            'settings' => [
                'fromEmail' => (string) ($settings['fromEmail'] ?? ''),
                'replyToEmail' => (string) ($settings['replyToEmail'] ?? ''),
            ],
        ];
    }

    /**
     * @param  mixed  $templates
     * @return array<int, array{id:string,name:string,subject:string,body:string}>
     */
    private static function normalizeTemplates(mixed $templates): array
    {
        if ($templates instanceof Traversable) {
            $templates = iterator_to_array($templates);
        }

        if (! is_array($templates)) {
            return [];
        }

        $normalized = [];
        foreach ($templates as $template) {
            $normalized[] = [
                'id' => self::readString($template, ['uuid', 'id']),
                'name' => self::readString($template, ['name']),
                'subject' => self::readString($template, ['subject']),
                'body' => self::plainTextFromHtml(self::readString($template, ['body', 'html'])),
            ];
        }

        return $normalized;
    }

    /**
     * @param  mixed  $value
     * @return array<int, int>
     */
    private static function normalizeRecipientIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($recipientId): int => (int) $recipientId,
            $value
        )));
    }

    /**
     * @param  array<int, string>  $keys
     */
    private static function readString(mixed $source, array $keys): string
    {
        foreach ($keys as $key) {
            $value = null;
            if (is_array($source) && array_key_exists($key, $source)) {
                $value = $source[$key];
            } elseif (is_object($source) && isset($source->{$key})) {
                $value = $source->{$key};
            }

            $value = trim((string) ($value ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private static function plainTextFromHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $withBreaks = preg_replace('#<\s*(br\s*/?|/p|/div|/li|/tr|/h[1-6])\s*>#i', ' ', $html);
        $withBreaks = is_string($withBreaks) ? $withBreaks : $html;
        $stripped = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = preg_replace('/\s+/', ' ', $stripped);

        return trim(is_string($normalized) ? $normalized : $stripped);
    }
}
