<?php

namespace App\Support;

use App\Models\ReachConversation;
use App\Models\ReachConversationAttachment;
use App\Models\ReachConversationMessage;
use App\Models\Setting;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use Traversable;

final class ReachConversationWorkspacePayload
{
    public static function conversationRouteTemplate(string $routeName): string
    {
        return route($routeName, ['conversation' => '__CONVERSATION__']);
    }

    public static function attachmentRouteTemplate(string $routeName): string
    {
        return route($routeName, ['attachment' => '__ATTACHMENT__']);
    }

    /**
     * Normalize the shared conversations workspace payload for Blade and React.
     *
     * @param  array{
     *     scope?:string,
     *     folder?:string,
     *     search?:string,
     *     conversations?:mixed,
     *     selectedConversation?:ReachConversation|null,
     *     replySubject?:string|null,
     *     routes?:array<string, mixed>,
     *     showAdminColumns?:bool
     * }  $input
     * @return array<string, mixed>
     */
    public static function make(array $input): array
    {
        $selectedConversation = $input['selectedConversation'] ?? null;
        $routes = is_array($input['routes'] ?? null) ? $input['routes'] : [];

        return [
            'scope' => (string) ($input['scope'] ?? 'gym'),
            'folder' => self::normalizeFolder((string) ($input['folder'] ?? 'inbox')),
            'search' => trim((string) ($input['search'] ?? '')),
            'selectedConversationId' => $selectedConversation instanceof ReachConversation
                ? self::conversationIdentifier($selectedConversation)
                : null,
            'replySubject' => isset($input['replySubject']) ? (string) $input['replySubject'] : null,
            'replyFromEmail' => array_key_exists('replyFromEmail', $input)
                ? (string) ($input['replyFromEmail'] ?? '')
                : self::resolveReplyFromEmail(),
            'showAdminColumns' => (bool) ($input['showAdminColumns'] ?? false),
            'routes' => self::normalizeRoutes($routes),
            'conversations' => self::normalizeConversations($input['conversations'] ?? [], $routes),
            'selectedConversation' => $selectedConversation instanceof ReachConversation
                ? self::mapConversation($selectedConversation, $routes, true)
                : null,
        ];
    }

    /**
     * @param  mixed  $conversations
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeConversations(mixed $conversations, array $routes = []): array
    {
        if ($conversations instanceof LengthAwarePaginator) {
            return array_map(
                fn (ReachConversation $conversation): array => self::mapConversation($conversation, $routes),
                $conversations->items()
            );
        }

        if ($conversations instanceof Collection) {
            return $conversations->values()->map(
                fn ($conversation): array => self::mapConversation($conversation, $routes)
            )->all();
        }

        if ($conversations instanceof Traversable) {
            return collect(iterator_to_array($conversations))->values()->map(
                fn ($conversation): array => self::mapConversation($conversation, $routes)
            )->all();
        }

        if (is_array($conversations)) {
            return collect($conversations)->values()->map(
                fn ($conversation): array => self::mapConversation($conversation, $routes)
            )->all();
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $routes
     * @return array{index:mixed,show:mixed,reply:mixed,attachment:mixed}
     */
    private static function normalizeRoutes(array $routes): array
    {
        return [
            'index' => $routes['index'] ?? null,
            'show' => $routes['show'] ?? null,
            'reply' => $routes['reply'] ?? null,
            'attachment' => $routes['attachment'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $routes
     * @return array<string, mixed>
     */
    private static function mapConversation(ReachConversation|array $conversation, array $routes = [], bool $includeMessages = false): array
    {
        $conversation = $conversation instanceof ReachConversation ? $conversation : new ReachConversation($conversation);
        $identifier = self::conversationIdentifier($conversation);

        $mapped = [
            'id' => $identifier,
            'modelId' => $conversation->getKey(),
            'scope' => (string) ($conversation->scope ?? ''),
            'name' => self::firstNonEmpty([
                $conversation->external_name,
                $conversation->external_email,
                $conversation->recipient_email,
                'Unknown sender',
            ]),
            'email' => self::firstNonEmpty([
                $conversation->external_email,
                $conversation->recipient_email,
            ]),
            'recipientEmail' => $conversation->recipient_email,
            'subject' => (string) ($conversation->subject ?? ''),
            'preview' => (string) ($conversation->preview ?? ''),
            'unreadCount' => (int) ($conversation->unread_count ?? 0),
            'hasEvents' => (bool) ($conversation->has_events ?? false),
            'isOpen' => (bool) ($conversation->is_open ?? false),
            'timestamp' => self::conversationTimestamp($conversation),
            'lastMessageAt' => self::formatTimestamp($conversation->last_message_at ?? null),
            'lastEventAt' => self::formatTimestamp($conversation->last_event_at ?? null),
            'lastInboundAt' => self::formatTimestamp($conversation->last_inbound_at ?? null),
            'displayRoute' => self::resolveConversationRoute($routes['show'] ?? null, $identifier),
        ];

        if ($includeMessages) {
            $mapped['messages'] = $conversation->relationLoaded('messages')
                ? $conversation->messages->map(fn (ReachConversationMessage $message): array => self::mapMessage($message, $routes))->all()
                : [];
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $routes
     * @return array<string, mixed>
     */
    private static function mapMessage(ReachConversationMessage $message, array $routes = []): array
    {
        return [
            'id' => self::messageIdentifier($message),
            'modelId' => $message->getKey(),
            'direction' => (string) ($message->direction ?? ''),
            'kind' => (string) ($message->kind ?? ''),
            'eventType' => $message->event_type,
            'senderName' => self::firstNonEmpty([
                $message->from_name,
                $message->from_email,
                'Unknown sender',
            ]),
            'senderEmail' => $message->from_email,
            'toAddresses' => self::normalizeAddressList($message->to_addresses),
            'replyToAddresses' => self::normalizeAddressList($message->reply_to_addresses),
            'subject' => (string) ($message->subject ?? ''),
            'body' => self::messageBody($message),
            'htmlBody' => $message->html_body,
            'timestamp' => self::formatTimestamp($message->occurred_at ?? $message->created_at ?? null),
            'attachments' => $message->relationLoaded('attachments')
                ? $message->attachments->map(fn (ReachConversationAttachment $attachment): array => self::mapAttachment($attachment, $routes))->all()
                : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $routes
     * @return array<string, mixed>
     */
    private static function mapAttachment(ReachConversationAttachment $attachment, array $routes = []): array
    {
        return [
            'id' => self::attachmentIdentifier($attachment),
            'modelId' => $attachment->getKey(),
            'filename' => (string) ($attachment->filename ?? ''),
            'mimeType' => $attachment->mime_type,
            'size' => is_numeric($attachment->size) ? (int) $attachment->size : null,
            'disk' => $attachment->disk,
            'path' => $attachment->path,
            'isInline' => (bool) ($attachment->is_inline ?? false),
            'downloadUrl' => self::resolveAttachmentRoute($routes['attachment'] ?? null, self::attachmentIdentifier($attachment)),
        ];
    }

    private static function conversationIdentifier(ReachConversation $conversation): string
    {
        $uuid = trim((string) ($conversation->uuid ?? ''));

        return $uuid !== '' ? $uuid : (string) $conversation->getKey();
    }

    private static function messageIdentifier(ReachConversationMessage $message): string
    {
        $uuid = trim((string) ($message->uuid ?? ''));

        return $uuid !== '' ? $uuid : (string) $message->getKey();
    }

    private static function attachmentIdentifier(ReachConversationAttachment $attachment): string
    {
        $uuid = trim((string) ($attachment->uuid ?? ''));

        return $uuid !== '' ? $uuid : (string) $attachment->getKey();
    }

    private static function resolveReplyFromEmail(): string
    {
        $candidates = [
            (string) (Setting::get('mail_from_address') ?? ''),
            (string) (config('mail.from.address', '') ?? ''),
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private static function normalizeFolder(string $folder): string
    {
        return $folder === 'events' ? 'events' : 'inbox';
    }

    private static function conversationTimestamp(ReachConversation $conversation): ?string
    {
        return self::formatTimestamp(
            $conversation->last_message_at
            ?? $conversation->last_event_at
            ?? $conversation->last_inbound_at
            ?? $conversation->updated_at
            ?? $conversation->created_at
        );
    }

    private static function messageBody(ReachConversationMessage $message): string
    {
        $body = trim((string) ($message->text_body ?? ''));
        if ($body !== '') {
            return $body;
        }

        $htmlBody = trim((string) ($message->html_body ?? ''));
        if ($htmlBody === '') {
            return '';
        }

        // Drop <script>/<style> blocks including their contents, otherwise
        // strip_tags() leaves the raw CSS/JS as visible text.
        $withoutEmbedded = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $htmlBody);
        $withoutEmbedded = is_string($withoutEmbedded) ? $withoutEmbedded : $htmlBody;

        // Preserve paragraph and line breaks so the fallback reads sensibly.
        $withBreaks = preg_replace('#<\s*(br\s*/?|/p|/div|/li|/tr|/h[1-6])\s*>#i', "\n", $withoutEmbedded);
        $withBreaks = is_string($withBreaks) ? $withBreaks : $withoutEmbedded;

        $stripped = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = preg_replace("/[ \t]+/", ' ', $stripped);
        $normalized = is_string($normalized) ? $normalized : $stripped;
        $normalized = preg_replace("/ *\n */", "\n", $normalized);
        $normalized = is_string($normalized) ? $normalized : $stripped;
        $normalized = preg_replace("/\n{3,}/", "\n\n", $normalized);

        return trim(is_string($normalized) ? $normalized : $stripped);
    }

    private static function formatTimestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        try {
            return Carbon::parse((string) $value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param  mixed  $addresses
     * @return array<int, array{email:string, name:?string}>
     */
    private static function normalizeAddressList(mixed $addresses): array
    {
        if (! is_array($addresses)) {
            return [];
        }

        return collect($addresses)
            ->map(function ($address): ?array {
                if (! is_array($address)) {
                    return null;
                }

                $email = trim((string) ($address['email'] ?? ''));
                if ($email === '') {
                    return null;
                }

                $name = trim((string) ($address['name'] ?? ''));

                return [
                    'email' => $email,
                    'name' => $name !== '' ? $name : null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  mixed  $route
     */
    private static function resolveConversationRoute(mixed $route, string $identifier): ?string
    {
        if (! is_string($route) || trim($route) === '') {
            return null;
        }

        if (str_contains($route, '{conversation}')) {
            return str_replace('{conversation}', $identifier, $route);
        }

        if (str_contains($route, '__CONVERSATION__')) {
            return str_replace('__CONVERSATION__', $identifier, $route);
        }

        return $route;
    }

    /**
     * @param  mixed  $route
     */
    private static function resolveAttachmentRoute(mixed $route, string $identifier): ?string
    {
        if (! is_string($route) || trim($route) === '') {
            return null;
        }

        if (str_contains($route, '{attachment}') || str_contains($route, '%7Battachment%7D')) {
            return str_replace(['{attachment}', '%7Battachment%7D'], $identifier, $route);
        }

        if (str_contains($route, '__ATTACHMENT__')) {
            return str_replace('__ATTACHMENT__', $identifier, $route);
        }

        return $route;
    }
}
