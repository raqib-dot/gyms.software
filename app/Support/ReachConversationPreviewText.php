<?php

namespace App\Support;

class ReachConversationPreviewText
{
    public const DEFAULT_LIMIT = 130;

    public static function fromBodies(?string $textBody, ?string $htmlBody, int $limit = self::DEFAULT_LIMIT): ?string
    {
        $textPreview = self::clean($textBody, $limit);
        if ($textPreview !== null) {
            return $textPreview;
        }

        return self::clean($htmlBody, $limit);
    }

    public static function clean(?string $value, int $limit = self::DEFAULT_LIMIT): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        $text = self::stripEmailChrome($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = self::stripCssBlocks($text);
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text);

        if (self::looksLikeCssArtifact($text)) {
            $text = self::stripCssBlocks($text);
            $text = preg_replace('/\b(?:padding|margin|font-family|line-height|border-collapse|font-size|color|background(?:-color)?)\s*:\s*[^.;]+[.;]?/iu', ' ', $text) ?? $text;
            $text = preg_replace('/[{}]/u', ' ', $text) ?? $text;
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            $text = trim($text);
        }

        if ($text === '' || self::looksLikeCssArtifact($text)) {
            return null;
        }

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, max(0, $limit - 3))).'...';
    }

    private static function stripEmailChrome(string $value): string
    {
        $text = preg_replace('/<!--[\s\S]*?-->/u', ' ', $value) ?? $value;
        $text = preg_replace('/<head\b[^>]*>[\s\S]*?<\/head>/iu', ' ', $text) ?? $text;
        $text = preg_replace('/<(script|style|noscript|template)\b[^>]*>[\s\S]*?<\/\1>/iu', ' ', $text) ?? $text;
        $text = preg_replace(
            '/<([a-z][a-z0-9:-]*)\b[^>]*\bstyle=(["\'])[^"\']*(?:display\s*:\s*none|max-height\s*:\s*0|mso-hide\s*:\s*all|visibility\s*:\s*hidden|opacity\s*:\s*0)[^"\']*\2[^>]*>[\s\S]*?<\/\1>/iu',
            ' ',
            $text
        ) ?? $text;
        $text = preg_replace('/<\s*(br\s*\/?|\/p|\/div|\/li|\/tr|\/h[1-6]|\/td|\/th)\s*>/iu', ' ', $text) ?? $text;

        return trim(strip_tags($text));
    }

    private static function stripCssBlocks(string $value): string
    {
        $text = $value;

        for ($index = 0; $index < 4; $index++) {
            $next = preg_replace('/@(?:media|supports|font-face|keyframes)[^{]*\{(?:[^{}]|\{[^{}]*\})*\}/iu', ' ', $text) ?? $text;
            $next = preg_replace('/(?:^|\s)(?:[#.]?[a-z0-9_-]+(?:\s+[#.]?[a-z0-9_-]+)*|body|html|table|tbody|thead|tr|td|th|img|a|p|div|span|h[1-6]|\*)\s*\{[^{}]*\}/iu', ' ', $next) ?? $next;

            if ($next === $text) {
                break;
            }

            $text = $next;
        }

        return $text;
    }

    private static function looksLikeCssArtifact(string $value): bool
    {
        return (bool) preg_match(
            '/(?:#outlook|mso-|@media|@font-face|padding\s*:|margin\s*:|font-family\s*:|line-height\s*:|border-collapse\s*:|body\s*\{|html\s*\{|a\s*\{|\}\s*[.#a-z0-9_-]+\s*\{)/iu',
            $value
        );
    }
}
