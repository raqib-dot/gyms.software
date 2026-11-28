<?php

namespace App\Support\Website;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

final class WebsiteSafeHtmlSanitizer
{
    /**
     * @var array<string, array<int, string>>
     */
    private const ALLOWED_ATTRIBUTES = [
        'a' => ['href', 'rel', 'target', 'title'],
        'img' => ['alt', 'height', 'loading', 'src', 'title', 'width'],
        '*' => ['title'],
    ];

    /**
     * @var array<int, string>
     */
    private const ALLOWED_TAGS = [
        'a',
        'blockquote',
        'br',
        'div',
        'em',
        'h2',
        'h3',
        'h4',
        'hr',
        'img',
        'li',
        'ol',
        'p',
        'section',
        'span',
        'strong',
        'ul',
    ];

    /**
     * @var array<int, string>
     */
    private const REMOVE_WITH_CONTENT = [
        'audio',
        'button',
        'canvas',
        'embed',
        'form',
        'iframe',
        'input',
        'link',
        'math',
        'meta',
        'noscript',
        'object',
        'script',
        'select',
        'style',
        'svg',
        'textarea',
        'video',
    ];

    public function sanitize(?string $html): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        $document->loadHTML(
            '<!DOCTYPE html><html><body><div id="website-safe-html-root">' . $html . '</div></body></html>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = (new DOMXPath($document))->query('//*[@id="website-safe-html-root"]')->item(0);

        if (!$root instanceof DOMElement) {
            return '';
        }

        $this->sanitizeChildren($root);

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $document->saveHTML($child);
        }

        return trim($output);
    }

    private function sanitizeChildren(DOMNode $node): void
    {
        $child = $node->firstChild;

        while ($child !== null) {
            $next = $child->nextSibling;

            if (!$child instanceof DOMElement) {
                $child = $next;

                continue;
            }

            $tag = strtolower($child->nodeName);

            if (in_array($tag, self::REMOVE_WITH_CONTENT, true)) {
                $child->parentNode?->removeChild($child);
                $child = $next;

                continue;
            }

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                $this->unwrapElement($child);
                $child = $node->firstChild;

                continue;
            }

            $this->sanitizeAttributes($child, $tag);
            $this->sanitizeChildren($child);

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

    private function sanitizeAttributes(DOMElement $element, string $tag): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            $value = trim(html_entity_decode($attribute->value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if (str_starts_with($name, 'on') || !$this->attributeIsAllowed($tag, $name)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if (in_array($name, ['href', 'src'], true) && !$this->urlIsSafe($value, $name === 'src')) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if ($name === 'target' && !in_array($value, ['_blank', '_self'], true)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if (in_array($name, ['width', 'height'], true) && !preg_match('/^\d{1,4}$/', $value)) {
                $element->removeAttribute($attribute->name);

                continue;
            }

            if ($name === 'loading' && !in_array($value, ['lazy', 'eager'], true)) {
                $element->removeAttribute($attribute->name);
            }
        }

        if ($tag === 'a' && $element->getAttribute('target') === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }

        if ($tag === 'img' && !$element->hasAttribute('loading')) {
            $element->setAttribute('loading', 'lazy');
        }
    }

    private function attributeIsAllowed(string $tag, string $attribute): bool
    {
        return in_array($attribute, self::ALLOWED_ATTRIBUTES[$tag] ?? [], true)
            || in_array($attribute, self::ALLOWED_ATTRIBUTES['*'], true);
    }

    private function urlIsSafe(string $url, bool $image): bool
    {
        if ($url === '') {
            return false;
        }

        if (str_starts_with($url, '#') || str_starts_with($url, '/')) {
            return true;
        }

        if (preg_match('/^https?:\/\//i', $url) === 1) {
            return true;
        }

        if (!$image && preg_match('/^(mailto|tel):/i', $url) === 1) {
            return true;
        }

        return false;
    }
}
