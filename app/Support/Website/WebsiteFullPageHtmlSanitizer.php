<?php

namespace App\Support\Website;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

final class WebsiteFullPageHtmlSanitizer
{
    /**
     * @var array<int, string>
     */
    private const ALLOWED_TAGS = [
        'a',
        'article',
        'aside',
        'b',
        'blockquote',
        'body',
        'br',
        'button',
        'code',
        'dd',
        'div',
        'dl',
        'dt',
        'em',
        'figcaption',
        'figure',
        'footer',
        'form',
        'h1',
        'h2',
        'h3',
        'h4',
        'h5',
        'h6',
        'head',
        'header',
        'hr',
        'html',
        'i',
        'img',
        'input',
        'label',
        'li',
        'link',
        'main',
        'meta',
        'nav',
        'noscript',
        'ol',
        'option',
        'p',
        'picture',
        'pre',
        'section',
        'select',
        'small',
        'source',
        'span',
        'strong',
        'style',
        'table',
        'tbody',
        'td',
        'textarea',
        'tfoot',
        'th',
        'thead',
        'title',
        'tr',
        'ul',
    ];

    /**
     * @var array<int, string>
     */
    private const REMOVE_WITH_CONTENT = [
        'audio',
        'canvas',
        'embed',
        'iframe',
        'math',
        'object',
        'script',
        'video',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const TAG_ATTRIBUTES = [
        // hreflang marks a link to another language version on purpose, which
        // WebsiteFullPageOverrideRenderer then leaves pointing there.
        'a' => ['download', 'href', 'hreflang', 'rel', 'target'],
        'button' => ['disabled', 'name', 'type', 'value'],
        'form' => ['action', 'method'],
        'img' => ['alt', 'decoding', 'height', 'loading', 'src', 'srcset', 'width'],
        'input' => ['autocomplete', 'checked', 'disabled', 'name', 'placeholder', 'required', 'type', 'value'],
        'label' => ['for'],
        'link' => ['as', 'crossorigin', 'href', 'integrity', 'media', 'referrerpolicy', 'rel', 'type'],
        'meta' => ['charset', 'content', 'http-equiv', 'name', 'property'],
        'option' => ['disabled', 'selected', 'value'],
        'select' => ['disabled', 'multiple', 'name', 'required'],
        'source' => ['media', 'src', 'srcset', 'type'],
        'textarea' => ['disabled', 'name', 'placeholder', 'required', 'rows'],
    ];

    /**
     * @var array<int, string>
     */
    private const GLOBAL_ATTRIBUTES = [
        'autocomplete',
        'class',
        'dir',
        'hidden',
        'id',
        'lang',
        'role',
        'style',
        'tabindex',
        'title',
    ];

    // Static icon geometry only. SVG links, animation and embedded HTML must
    // never inherit the more permissive HTML element/attribute policy.
    private const SVG_TAGS = ['svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'title', 'desc'];

    private const SVG_ATTRIBUTES = ['viewbox', 'xmlns', 'width', 'height', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'points', 'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'transform', 'preserveaspectratio', 'focusable'];

    public function sanitize(?string $html): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        $html = $this->moveLeadingContentIntoBody($html);
        $isDocument = preg_match('/^\s*(<!doctype|<html|<head|<body)/i', $html) === 1;
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        if ($isDocument) {
            $document->loadHTML($html);
            $this->sanitizeChildren($document);
            $output = $document->saveHTML();
        } else {
            $document->loadHTML(
                '<!DOCTYPE html><html><body><div id="website-full-page-html-root">'.$html.'</div></body></html>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );

            $root = (new DOMXPath($document))->query('//*[@id="website-full-page-html-root"]')->item(0);

            if (! $root instanceof DOMElement) {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);

                return '';
            }

            $this->sanitizeChildren($root);
            $output = '';

            foreach ($root->childNodes as $child) {
                $output .= $document->saveHTML($child);
            }
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return trim((string) $output);
    }

    /**
     * Content in front of <!doctype html> or <html> belongs at the top of the
     * page body. Left there, the whole page is read as a fragment: its doctype,
     * head and body tags are dropped and the head's tags land in the body.
     */
    private function moveLeadingContentIntoBody(string $html): string
    {
        if (preg_match('/<!doctype\b|<html\b/i', $html, $match, PREG_OFFSET_CAPTURE) !== 1 || $match[0][1] === 0) {
            return $html;
        }

        $leading = substr($html, 0, $match[0][1]);
        $document = substr($html, $match[0][1]);

        foreach (['/<body\b[^>]*>/i', '/<\/head\s*>/i', '/<html\b[^>]*>/i', '/<!doctype[^>]*>/i'] as $anchor) {
            if (preg_match($anchor, $document, $found, PREG_OFFSET_CAPTURE) === 1) {
                return substr_replace($document, $leading, $found[0][1] + strlen($found[0][0]), 0);
            }
        }

        return $html;
    }

    private function sanitizeChildren(DOMNode $node, bool $insideSvg = false): void
    {
        $child = $node->firstChild;

        while ($child !== null) {
            $next = $child->nextSibling;

            if (! $child instanceof DOMElement) {
                $child = $next;

                continue;
            }

            $tag = strtolower($child->nodeName);
            $isSvg = $insideSvg || $tag === 'svg';

            if (in_array($tag, self::REMOVE_WITH_CONTENT, true)
                || ($isSvg && ! in_array($tag, self::SVG_TAGS, true))
                || ($tag === 'link' && (strtolower($child->getAttribute('rel')) === 'modulepreload' || strtolower($child->getAttribute('as')) === 'script'))
                || ($tag === 'style' && $child->getAttribute('id') === '__fpe_styles__')) {
                $child->parentNode?->removeChild($child);
                $child = $next;

                continue;
            }

            if (! $isSvg && ! in_array($tag, self::ALLOWED_TAGS, true)) {
                $this->unwrapElement($child);
                $child = $node->firstChild;

                continue;
            }

            $this->sanitizeAttributes($child, $tag, $isSvg);
            $this->sanitizeChildren($child, $isSvg);

            $child = $next;
        }
    }

    private function unwrapElement(DOMElement $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    private function sanitizeAttributes(DOMElement $element, string $tag, bool $isSvg = false): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            $value = trim(html_entity_decode($attribute->value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            $allowed = $isSvg
                ? in_array($name, self::SVG_ATTRIBUTES, true) || $this->attributeIsAllowed('', $name)
                : $this->attributeIsAllowed($tag, $name);

            if (str_starts_with($name, 'on') || ! $allowed) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if (in_array($name, ['href', 'src', 'action'], true) && ! $this->urlIsSafe($value, $name === 'src')) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if ($name === 'srcset' && ! $this->srcsetIsSafe($value)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if (($name === 'style' || ($isSvg && in_array($name, ['fill', 'stroke'], true))) && ! $this->styleIsSafe($value)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if ($name === 'target' && ! in_array($value, ['_blank', '_self', '_parent', '_top'], true)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if ($name === 'method' && ! in_array(strtolower($value), ['get', 'post'], true)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if ($name === 'type' && in_array($tag, ['button', 'input'], true) && preg_match('/^[a-z0-9_-]+$/i', $value) !== 1) {
                $element->removeAttribute($attribute->name);
            }

            if ($isSvg && in_array($name, ['viewbox', 'preserveaspectratio'], true)) {
                $element->removeAttribute($attribute->name);
                $element->setAttribute($name === 'viewbox' ? 'viewBox' : 'preserveAspectRatio', $value);
            }
        }

        if ($tag === 'a' && $element->getAttribute('target') === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }

        if ($tag === 'img' && ! $element->hasAttribute('loading')) {
            $element->setAttribute('loading', 'lazy');
        }
    }

    private function attributeIsAllowed(string $tag, string $attribute): bool
    {
        return in_array($attribute, self::GLOBAL_ATTRIBUTES, true)
            || in_array($attribute, self::TAG_ATTRIBUTES[$tag] ?? [], true)
            || str_starts_with($attribute, 'aria-')
            || str_starts_with($attribute, 'data-');
    }

    private function srcsetIsSafe(string $srcset): bool
    {
        foreach (explode(',', $srcset) as $candidate) {
            $parts = preg_split('/\s+/', trim($candidate)) ?: [];
            $url = $parts[0] ?? '';

            if (! $this->urlIsSafe($url, true)) {
                return false;
            }
        }

        return true;
    }

    private function styleIsSafe(string $style): bool
    {
        return preg_match('/expression\s*\(|javascript\s*:|behavior\s*:|url\s*\(/i', $style) !== 1;
    }

    private function urlIsSafe(string $url, bool $image): bool
    {
        if ($url === '') {
            return false;
        }

        if (str_starts_with($url, '#') || str_starts_with($url, '/') || str_starts_with($url, './') || str_starts_with($url, '../')) {
            return true;
        }

        if (preg_match('/^https?:\/\//i', $url) === 1) {
            return true;
        }

        if (! $image && preg_match('/^(mailto|tel):/i', $url) === 1) {
            return true;
        }

        return false;
    }
}
