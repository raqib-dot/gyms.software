<?php

namespace App\Services\ReachEditor;

use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Str;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

class HtmlImportService
{
    public function import(string $html, ?string $sourceUrl = null): array
    {
        return $this->importWithDiagnostics($html, $sourceUrl)['design'];
    }

    public function importWithDiagnostics(string $html, ?string $sourceUrl = null): array
    {
        $dom = new DOMDocument();
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        $normalized = $this->normalizeHtmlEntities($html);
        $normalized = $this->inlineClassBasedCss($normalized);

        try {
            // Pre-convert HTML5 named entities to Unicode so libxml doesn't mangle them.
            // Also use the XML encoding declaration instead of mb_convert_encoding
            // (which was removed in PHP 8.4).
            $dom->loadHTML('<?xml encoding="UTF-8">' . $normalized);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        $root = $dom->documentElement;
        $container = $body ?: $root;

        if (!$container instanceof DOMNode) {
            $design = $this->fallbackDesign($normalized);

            return [
                'design' => $design,
                'diagnostics' => $this->buildImportDiagnostics($design),
            ];
        }

        $direction = $root?->getAttribute('dir') ?: $body?->getAttribute('dir') ?: 'ltr';
        $direction = strtolower($direction) === 'rtl' ? 'rtl' : 'ltr';

        $backgroundColor = $this->extractCssProperty($body?->getAttribute('style') ?? '', 'background-color')
            ?: $this->extractCssProperty($body?->getAttribute('style') ?? '', 'background')
            ?: '#f4f4f4';
        $preheaderText = $this->extractHiddenPreheaderText($container);

        $this->applySemanticClassFallbackStyles($container, $normalized);
        $baseUrl = $this->resolveBaseUrl($dom, $sourceUrl);
        $this->absolutizeDomAssetUrls($container, $baseUrl);
        $blocks    = $this->parseBlocks($container, $dom);

        if ($this->isSingleHtmlBlock($blocks)) {
            $semanticBlocks = $this->parseSemanticTemplateBlocks($container, $dom);
            if ($semanticBlocks !== []) {
                $blocks = $semanticBlocks;
            }
        }

        if (empty($blocks)) {
            $blocks = [$this->makeHtmlBlock($this->innerHtml($container) ?: '<p></p>')];
        }

        $design = [
            'schemaVersion' => '1.0',
            'body' => [
                'id'     => 'body',
                'values' => [
                    'backgroundColor' => $backgroundColor,
                    'contentWidth'    => '600px',
                    'fontFamily'      => 'Arial, sans-serif',
                    'linkColor'       => '#3b82f6',
                    'preheaderText'   => $preheaderText,
                    'direction'       => $direction,
                ],
                'rows' => [
                    [
                        'id'      => Str::random(8),
                        'cells'   => [12],
                        'columns' => [
                            [
                                'id'     => Str::random(8),
                                'values' => [
                                    'backgroundColor' => '',
                                    'padding'         => '0px',
                                    'verticalAlign'   => 'top',
                                ],
                                'blocks' => $blocks,
                            ],
                        ],
                        'values' => [
                            'backgroundColor' => '',
                            'backgroundImage' => null,
                            'padding'         => '0px',
                            'fullWidth'        => false,
                            'noStackOnMobile'  => false,
                            'reverseStack'     => false,
                            'displayCondition' => null,
                            'deletable'        => true,
                            'draggable'        => true,
                            'duplicatable'     => true,
                            'locked'           => false,
                        ],
                    ],
                ],
            ],
        ];

        return [
            'design' => $design,
            'diagnostics' => $this->buildImportDiagnostics($design),
        ];
    }

    protected function fallbackDesign(string $html): array
    {
        $trimmed = trim($html);
        $fallbackHtml = $trimmed !== '' ? $trimmed : '<p></p>';

        return [
            'schemaVersion' => '1.0',
            'body' => [
                'id'     => 'body',
                'values' => [
                    'backgroundColor' => '#f4f4f4',
                    'contentWidth'    => '600px',
                    'fontFamily'      => 'Arial, sans-serif',
                    'linkColor'       => '#3b82f6',
                    'preheaderText'   => '',
                    'direction'       => 'ltr',
                ],
                'rows' => [
                    [
                        'id'      => Str::random(8),
                        'cells'   => [12],
                        'columns' => [
                            [
                                'id'     => Str::random(8),
                                'values' => [
                                    'backgroundColor' => '',
                                    'padding'         => '0px',
                                    'verticalAlign'   => 'top',
                                ],
                                'blocks' => [$this->makeHtmlBlock($fallbackHtml)],
                            ],
                        ],
                        'values' => [
                            'backgroundColor' => '',
                            'backgroundImage' => null,
                            'padding'         => '0px',
                            'fullWidth'        => false,
                            'noStackOnMobile'  => false,
                            'reverseStack'     => false,
                            'displayCondition' => null,
                            'deletable'        => true,
                            'draggable'        => true,
                            'duplicatable'     => true,
                            'locked'           => false,
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function buildImportDiagnostics(array $design): array
    {
        $nativeBlocks = [];
        $customHtmlBlocks = [];

        foreach (($design['body']['rows'] ?? []) as $row) {
            foreach (($row['columns'] ?? []) as $column) {
                foreach (($column['blocks'] ?? []) as $block) {
                    if (!is_array($block)) {
                        continue;
                    }

                    $entry = [
                        'id' => (string) ($block['id'] ?? ''),
                        'type' => (string) ($block['type'] ?? 'text'),
                    ];

                    if (($block['type'] ?? null) === 'html') {
                        $customHtmlBlocks[] = $entry;
                    } else {
                        $nativeBlocks[] = $entry;
                    }
                }
            }
        }

        $nativeTypes = array_values(array_unique(array_filter(array_map(static fn (array $entry): string => $entry['type'], $nativeBlocks))));

        return [
            'native_blocks' => [
                'count' => count($nativeBlocks),
                'types' => $nativeTypes,
                'items' => $nativeBlocks,
            ],
            'custom_html_blocks' => [
                'count' => count($customHtmlBlocks),
                'items' => $customHtmlBlocks,
            ],
            'dropped_nodes' => [],
            'rewritten_attributes' => [],
            'warnings' => $customHtmlBlocks === [] ? [] : [
                'One or more regions were preserved as custom HTML blocks.',
            ],
            'unsupported_constructs' => [],
        ];
    }

    // ── Block parsing ─────────────────────────────────────────────────────────

    /**
     * Walk the top-level children of $container and convert each to the most
     * appropriate block type.  Complex elements (tables, divs with nested
     * structure, etc.) are accumulated as raw HTML blocks.
     */
    protected function parseBlocks(DOMNode $container, DOMDocument $dom): array
    {
        $blocks      = [];
        $pendingHtml = '';

        foreach ($container->childNodes as $node) {
            // Skip whitespace-only text nodes
            if ($node->nodeType === XML_TEXT_NODE) {
                if (trim($node->textContent ?? '') !== '') {
                    $pendingHtml .= $dom->saveHTML($node);
                }
                continue;
            }

            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            $tag = strtolower($node->nodeName);

            // Headings → heading blocks
            if (in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                $blocks[] = $this->makeHeadingBlock($node, $tag);
                continue;
            }

            // Paragraphs → text blocks
            if ($tag === 'p') {
                [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);

                $buttonAnchor = $this->extractSingleAnchorFromParagraph($node);
                if ($buttonAnchor instanceof DOMElement && $this->isButtonLikeAnchor($buttonAnchor)) {
                    $blocks[] = $this->makeButtonBlock($buttonAnchor, $node instanceof DOMElement ? $node : null);
                    continue;
                }

                $blocks[] = $this->makeTextBlock($node);
                continue;
            }

            // Bare <img> → image block
            if ($tag === 'img') {
                [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                $blocks[] = $this->makeImageBlock($node);
                continue;
            }

            // <a><img/></a> → image block with link
            if ($tag === 'a' && $this->isImageOnlyLink($node)) {
                [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                $imgNode = $this->findFirstImage($node);
                if ($imgNode) {
                    $href = ($node instanceof DOMElement) ? $node->getAttribute('href') : '';
                    $blocks[] = $this->makeImageBlock($imgNode, (string) $href);
                }
                continue;
            }

            // <hr> → divider block
            if ($tag === 'hr') {
                [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                $blocks[] = $this->makeDividerBlock($node);
                continue;
            }

            // <ul>/<ol> → list block
            if ($tag === 'ul' || $tag === 'ol') {
                [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                $blocks[] = $this->makeListBlock($node, $tag);
                continue;
            }

            // Presentation tables (role="presentation" or MailCast mc-* classes) → descend into cells
            if ($tag === 'table' && $this->isPresentationTable($node) && $this->shouldDescendTopLevelPresentationTable($node)) {
                $tableBlocks = $this->descendPresentationTable($node, $dom);
                if ($tableBlocks !== []) {
                    [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                    $blocks = array_merge($blocks, $tableBlocks);
                    continue;
                }
            }

            // Divs that contain block-level children → recurse instead of emitting raw HTML
            if ($tag === 'div') {
                $divBlocks = $this->parseSemanticSectionChildren($node, $dom);
                if ($divBlocks !== []) {
                    [$blocks, $pendingHtml] = $this->flushPending($blocks, $pendingHtml);
                    $blocks = array_merge($blocks, $divBlocks);
                    continue;
                }
            }

            // Everything else → raw HTML block
            $pendingHtml .= $dom->saveHTML($node);
        }

        [$blocks] = $this->flushPending($blocks, $pendingHtml);

        return $blocks;
    }

    /**
     * @return array{array, string}
     */
    protected function flushPending(array $blocks, string $pendingHtml): array
    {
        $trimmed = trim($pendingHtml);
        if ($trimmed !== '') {
            $blocks[] = $this->makeHtmlBlock($trimmed);
        }

        return [$blocks, ''];
    }

    // ── Block factories ───────────────────────────────────────────────────────

    protected function makeHeadingBlock(DOMNode $node, string $tag): array
    {
        $level = in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) ? $tag : 'h2';
        $text  = trim($node->textContent ?? '');
        $style = ($node instanceof DOMElement) ? ($node->getAttribute('style') ?? '') : '';
        $align = $this->extractCssProperty($style, 'text-align') ?: 'left';

        return [
            'id'     => Str::random(8),
            'type'   => 'heading',
            'values' => [
                'level'            => $level,
                'text'             => $text,
                'align'            => $align,
                'containerPadding' => '10px',
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    protected function makeTextBlock(DOMNode $node): array
    {
        $innerHtml = $this->innerHtml($node);
        $style     = ($node instanceof DOMElement) ? ($node->getAttribute('style') ?? '') : '';
        $align     = $this->extractCssProperty($style, 'text-align') ?: 'left';

        return [
            'id'     => Str::random(8),
            'type'   => 'text',
            'values' => [
                'html'             => '<p style="text-align:' . $align . ';">' . $innerHtml . '</p>',
                'containerPadding' => '10px',
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    protected function makeTextBlockFromHtml(string $html, string $containerPadding = '10px'): array
    {
        return [
            'id'     => Str::random(8),
            'type'   => 'text',
            'values' => [
                'html'             => trim($html) !== '' ? trim($html) : '<p></p>',
                'containerPadding' => $containerPadding,
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    protected function makeImageBlock(DOMNode $imgNode, string $linkHref = ''): array
    {
        $src          = ($imgNode instanceof DOMElement) ? $imgNode->getAttribute('src')   : '';
        $alt          = ($imgNode instanceof DOMElement) ? $imgNode->getAttribute('alt')   : '';
        $width        = ($imgNode instanceof DOMElement) ? ($imgNode->getAttribute('width') ?: '100%') : '100%';
        $style        = ($imgNode instanceof DOMElement) ? ($imgNode->getAttribute('style') ?? '') : '';
        $borderRadius = $this->extractCssProperty($style, 'border-radius') ?: '0px';

        $values = [
            'src'              => $src,
            'alt'              => $alt,
            'width'            => $width,
            'borderRadius'     => $borderRadius,
            'align'            => 'center',
            'containerPadding' => '10px',
            'hideOnMobile'     => false,
            'displayCondition' => null,
        ];

        if ($linkHref !== '') {
            $values['link'] = [
                'href'   => $linkHref,
                'target' => '_blank',
                'type'   => 'url',
            ];
        }

        return [
            'id'     => Str::random(8),
            'type'   => 'image',
            'values' => $values,
        ];
    }

    protected function makeDividerBlock(DOMNode $node): array
    {
        $style = ($node instanceof DOMElement) ? ($node->getAttribute('style') ?? '') : '';
        $color = $this->extractCssProperty($style, 'border-color')
            ?: $this->extractCssProperty($style, 'border-top-color')
            ?: '#e5e7eb';

        return [
            'id'     => Str::random(8),
            'type'   => 'divider',
            'values' => [
                'color'            => $color,
                'thickness'        => '1px',
                'width'            => '100%',
                'style'            => 'solid',
                'containerPadding' => '10px',
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    protected function makeButtonBlock(DOMElement $anchor, ?DOMElement $context = null): array
    {
        $style = $anchor->getAttribute('style') ?? '';
        $contextStyle = $context?->getAttribute('style') ?? '';

        $text = trim($anchor->textContent ?? '');
        if ($text === '') {
            $text = 'Click Here';
        }

        $href = trim((string) $anchor->getAttribute('href'));
        if ($href === '') {
            $href = '#';
        }

        $target = trim((string) $anchor->getAttribute('target'));
        if ($target === '') {
            $target = '_blank';
        }

        $background = $this->extractCssProperty($style, 'background-color')
            ?: $this->extractCssProperty($style, 'background')
            ?: '#3b82f6';
        if (!$this->isLikelyFlatColor($background)) {
            $background = '#3b82f6';
        }

        $textColor = $this->extractCssProperty($style, 'color') ?: '#ffffff';

        $borderRadius = $this->extractCssProperty($style, 'border-radius') ?: '4px';
        $align = $this->extractCssProperty($contextStyle, 'text-align')
            ?: $this->extractCssProperty($style, 'text-align')
            ?: 'left';

        $padding = $this->extractCssProperty($style, 'padding') ?: '12px 24px';
        [$paddingTop, $paddingRight, $paddingBottom, $paddingLeft] = $this->expandPaddingShorthand($padding);

        return [
            'id'     => Str::random(8),
            'type'   => 'button',
            'values' => [
                'text'             => $text,
                'href'             => $href,
                'target'           => $target,
                'backgroundColor'  => $background,
                'textColor'        => $textColor,
                'borderRadius'     => $borderRadius,
                'paddingTop'       => $paddingTop,
                'paddingRight'     => $paddingRight,
                'paddingBottom'    => $paddingBottom,
                'paddingLeft'      => $paddingLeft,
                'align'            => $align,
                'width'            => 'auto',
                'containerPadding' => '10px',
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    protected function makeListBlock(DOMNode $listNode, string $tag): array
    {
        $items = [];

        foreach ($listNode->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE || strtolower($child->nodeName) !== 'li') {
                continue;
            }

            $itemText = trim($child->textContent ?? '');
            if ($itemText === '') {
                continue;
            }
            $items[] = preg_replace('/\s+/', ' ', $itemText);
        }

        $style = ($listNode instanceof DOMElement) ? ($listNode->getAttribute('style') ?? '') : '';
        $color = $this->extractCssProperty($style, 'color') ?: '#000000';

        return $this->makeListBlockFromItems($items, strtolower($tag) === 'ol' ? 'ol' : 'ul', $color);
    }

    protected function makeListBlockFromItems(array $items, string $listType = 'ul', string $color = '#000000'): array
    {
        $normalizedItems = [];
        foreach ($items as $item) {
            $itemText = preg_replace('/\s+/', ' ', trim((string) $item));
            if ($itemText === '') {
                continue;
            }
            $normalizedItems[] = $itemText;
        }

        if ($normalizedItems === []) {
            $normalizedItems[] = 'Item';
        }

        return [
            'id'     => Str::random(8),
            'type'   => 'list',
            'values' => [
                'items'            => $normalizedItems,
                'listType'         => strtolower($listType) === 'ol' ? 'ol' : 'ul',
                'color'            => $color,
                'align'            => 'left',
                'containerPadding' => '10px',
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    protected function makeHtmlBlock(string $html): array
    {
        return [
            'id'     => Str::random(8),
            'type'   => 'html',
            'values' => [
                'html'             => $html,
                'containerPadding' => '0px',
                'hideOnMobile'     => false,
                'displayCondition' => null,
            ],
        ];
    }

    // ── DOM helpers ───────────────────────────────────────────────────────────

    protected function isImageOnlyLink(DOMNode $anchor): bool
    {
        $elementCount = 0;

        foreach ($anchor->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE && trim($child->textContent ?? '') !== '') {
                return false;
            }
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $elementCount++;
                if (strtolower($child->nodeName) !== 'img') {
                    return false;
                }
            }
        }

        return $elementCount === 1;
    }

    protected function isSingleHtmlBlock(array $blocks): bool
    {
        return count($blocks) === 1 && (($blocks[0]['type'] ?? null) === 'html');
    }

    protected function parseSemanticTemplateBlocks(DOMNode $container, DOMDocument $dom): array
    {
        $card = $this->findFirstElementByClass($container, 'card');
        $scope = $card instanceof DOMElement ? $card : $container;

        $header = $this->findFirstElementByClass($scope, 'header');
        $content = $this->findFirstElementByClass($scope, 'content');
        $footer = $this->findFirstElementByClass($scope, 'footer');

        if (!$card instanceof DOMElement && !$content instanceof DOMElement && !$header instanceof DOMElement && !$footer instanceof DOMElement) {
            return [];
        }

        $blocks = [];

        if ($header instanceof DOMElement) {
            $headerHtml = trim($dom->saveHTML($header));
            if ($headerHtml !== '') {
                $blocks[] = $this->makeTextBlockFromHtml($headerHtml, '0px 0px 10px 0px');
            }
        }

        if ($content instanceof DOMElement) {
            $blocks = array_merge($blocks, $this->parseSemanticSectionChildren($content, $dom));
        } elseif ($card instanceof DOMElement) {
            $blocks = array_merge($blocks, $this->parseSemanticSectionChildren($card, $dom, ['header', 'footer']));
        }

        if ($footer instanceof DOMElement) {
            $footerHtml = trim($dom->saveHTML($footer));
            if ($footerHtml !== '') {
                $blocks[] = $this->makeTextBlockFromHtml($footerHtml);
            }
        }

        return $blocks;
    }

    protected function parseSemanticSectionChildren(DOMNode $section, DOMDocument $dom, array $skipClasses = []): array
    {
        $blocks = [];
        $pendingHtml = '';
        $children = iterator_to_array($section->childNodes);
        $childCount = count($children);

        for ($childIndex = 0; $childIndex < $childCount; $childIndex++) {
            $child = $children[$childIndex];
            if ($child->nodeType === XML_TEXT_NODE) {
                $text = trim($child->textContent ?? '');
                if ($text !== '') {
                    $pendingHtml .= '<p>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
                }
                continue;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            if ($skipClasses !== []) {
                foreach ($skipClasses as $skipClass) {
                    if ($this->elementHasClass($child, $skipClass)) {
                        continue 2;
                    }
                }
            }

            $tag = strtolower($child->nodeName);

            if ($tag === 'p') {
                $checkmarkItems = $this->collectCheckmarkParagraphItems($children, $childIndex);
                if ($checkmarkItems !== []) {
                    [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);
                    $blocks[] = $this->makeListBlockFromItems($checkmarkItems, 'ul');
                    continue;
                }

                [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);

                $imageData = $this->extractSingleImageFromParagraph($child);
                if (is_array($imageData) && ($imageData['img'] ?? null) instanceof DOMElement) {
                    $blocks[] = $this->makeImageBlock($imageData['img'], (string) ($imageData['linkHref'] ?? ''));
                    continue;
                }

                $buttonAnchor = $this->extractSingleAnchorFromParagraph($child);
                if ($buttonAnchor instanceof DOMElement && $this->isButtonLikeAnchor($buttonAnchor)) {
                    $blocks[] = $this->makeButtonBlock($buttonAnchor, $child);
                    continue;
                }

                $blocks[] = $this->makeTextBlock($child);
                continue;
            }

            if (in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);
                $blocks[] = $this->makeHeadingBlock($child, $tag);
                continue;
            }

            if ($tag === 'img') {
                [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);
                $blocks[] = $this->makeImageBlock($child);
                continue;
            }

            if ($tag === 'ul' || $tag === 'ol') {
                [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);
                $blocks[] = $this->makeListBlock($child, $tag);
                continue;
            }

            if ($tag === 'div') {
                $nestedBlocks = $this->parseSemanticSectionChildren($child, $dom, $skipClasses);
                if ($nestedBlocks !== []) {
                    [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);
                    $blocks = array_merge($blocks, $nestedBlocks);
                    continue;
                }
            }

            // Presentation tables → descend into cells
            if ($tag === 'table' && $this->isPresentationTable($child)) {
                $tableBlocks = $this->descendPresentationTable($child, $dom, $skipClasses);
                if ($tableBlocks !== []) {
                    [$blocks, $pendingHtml] = $this->flushPendingRichText($blocks, $pendingHtml);
                    $blocks = array_merge($blocks, $tableBlocks);
                    continue;
                }
            }

            $pendingHtml .= $dom->saveHTML($child);
        }

        [$blocks] = $this->flushPendingRichText($blocks, $pendingHtml);

        return $blocks;
    }

    protected function collectCheckmarkParagraphItems(array $siblings, int &$index): array
    {
        $items = [];
        $cursor = $index;
        $count = count($siblings);

        while ($cursor < $count) {
            $markerNode = $siblings[$cursor] ?? null;
            if (!$markerNode instanceof DOMElement || strtolower($markerNode->nodeName) !== 'p') {
                break;
            }

            if (!$this->isStandaloneCheckmarkParagraph($markerNode)) {
                break;
            }

            $contentIndex = $this->nextMeaningfulSiblingIndex($siblings, $cursor + 1);
            if ($contentIndex === null) {
                break;
            }

            $contentNode = $siblings[$contentIndex] ?? null;
            if (!$contentNode instanceof DOMElement || strtolower($contentNode->nodeName) !== 'p') {
                break;
            }

            if ($this->extractSingleImageFromParagraph($contentNode) !== null) {
                break;
            }

            $anchor = $this->extractSingleAnchorFromParagraph($contentNode);
            if ($anchor instanceof DOMElement && $this->isButtonLikeAnchor($anchor)) {
                break;
            }

            $contentText = $this->normalizedNodeText($contentNode);
            if ($contentText === '') {
                break;
            }

            $items[] = $contentText;
            $cursor = $this->nextSiblingIndexAfterContent($siblings, $contentIndex + 1);
        }

        if ($items === []) {
            return [];
        }

        $index = max(0, $cursor - 1);

        return $items;
    }

    protected function isStandaloneCheckmarkParagraph(DOMElement $paragraph): bool
    {
        $text = $this->normalizedNodeText($paragraph);
        if ($text === '') {
            return false;
        }

        // Strip emoji variation selectors so all checkmark forms normalize consistently.
        $text = (string) preg_replace('/[\x{FE0E}\x{FE0F}]/u', '', $text);

        return in_array($text, ["\u{2713}", "\u{2714}", "\u{2705}"], true);
    }

    protected function normalizedNodeText(DOMNode $node): string
    {
        $text = preg_replace('/\s+/u', ' ', trim($node->textContent ?? ''));

        return is_string($text) ? $text : '';
    }

    protected function nextMeaningfulSiblingIndex(array $siblings, int $startIndex): ?int
    {
        $count = count($siblings);
        for ($i = $startIndex; $i < $count; $i++) {
            if ($siblings[$i]->nodeType === XML_TEXT_NODE && trim($siblings[$i]->textContent ?? '') === '') {
                continue;
            }

            return $i;
        }

        return null;
    }

    protected function nextSiblingIndexAfterContent(array $siblings, int $startIndex): int
    {
        $next = $this->nextMeaningfulSiblingIndex($siblings, $startIndex);

        return $next ?? count($siblings);
    }

    /**
     * @return array{array, string}
     */
    protected function flushPendingRichText(array $blocks, string $pendingHtml): array
    {
        $trimmed = trim($pendingHtml);
        if ($trimmed !== '') {
            $blocks[] = $this->makeTextBlockFromHtml($trimmed);
        }

        return [$blocks, ''];
    }

    protected function findFirstImage(DOMNode $node): ?DOMNode
    {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE && strtolower($child->nodeName) === 'img') {
                return $child;
            }
        }

        return null;
    }

    protected function extractSingleAnchorFromParagraph(DOMNode $paragraph): ?DOMElement
    {
        $anchor = null;

        foreach ($paragraph->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE && trim($child->textContent ?? '') !== '') {
                return null;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            if (strtolower($child->nodeName) !== 'a') {
                return null;
            }

            if ($anchor !== null) {
                return null;
            }

            $anchor = $child;
        }

        return $anchor;
    }

    protected function extractSingleImageFromParagraph(DOMElement $paragraph): ?array
    {
        $image = null;
        $linkHref = '';

        foreach ($paragraph->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE && trim($child->textContent ?? '') !== '') {
                return null;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if ($tag === 'img') {
                if ($image !== null) {
                    return null;
                }
                $image = $child;
                continue;
            }

            if ($tag === 'a' && $this->isImageOnlyLink($child)) {
                if ($image !== null) {
                    return null;
                }

                $found = $this->findFirstImage($child);
                if (!$found instanceof DOMElement) {
                    return null;
                }

                $image = $found;
                $linkHref = (string) $child->getAttribute('href');
                continue;
            }

            return null;
        }

        if (!$image instanceof DOMElement) {
            return null;
        }

        return [
            'img' => $image,
            'linkHref' => $linkHref,
        ];
    }

    protected function isButtonLikeAnchor(DOMElement $anchor): bool
    {
        if ($this->elementHasClass($anchor, 'btn')) {
            return true;
        }

        $style = (string) $anchor->getAttribute('style');
        if ($style === '') {
            return false;
        }

        return $this->extractCssProperty($style, 'background') !== null
            || $this->extractCssProperty($style, 'background-color') !== null
            || $this->extractCssProperty($style, 'border-radius') !== null;
    }

    protected function findFirstElementByClass(DOMNode $node, string $className): ?DOMElement
    {
        if ($node instanceof DOMElement && $this->elementHasClass($node, $className)) {
            return $node;
        }

        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMNode) {
                continue;
            }

            $found = $this->findFirstElementByClass($child, $className);
            if ($found instanceof DOMElement) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Detect whether a <table> element is a layout/presentation table that we
     * should descend into (rather than treat as opaque HTML).
     *
     * We recognise:
     *   1. role="presentation"
     *   2. MailCast's own layout class names (mc-row, mc-wrap, mc-col, …)
     */
    protected function isPresentationTable(DOMNode $node): bool
    {
        if (!$node instanceof DOMElement) {
            return false;
        }

        $role = strtolower(trim((string) $node->getAttribute('role')));
        if ($role === 'presentation') {
            return true;
        }

        $classAttr = trim((string) $node->getAttribute('class'));
        if ($classAttr !== '' && preg_match('/\bmc-(?:row|wrap|col|layout|table)\b/i', $classAttr)) {
            return true;
        }

        return false;
    }

    /**
     * Descend only when the top-level table looks like MailCast/editor scaffold
     * markup. Generic role="presentation" snippets should stay intact and be
     * handled by semantic fallback conversion.
     */
    protected function shouldDescendTopLevelPresentationTable(DOMNode $table): bool
    {
        if (!$table instanceof DOMElement) {
            return false;
        }

        if ($this->elementHasMailcastClass($table)) {
            return true;
        }

        foreach ($table->getElementsByTagName('*') as $descendant) {
            if ($descendant instanceof DOMElement && $this->elementHasMailcastClass($descendant)) {
                return true;
            }
        }

        return false;
    }

    protected function elementHasMailcastClass(DOMElement $element): bool
    {
        $classAttr = trim((string) $element->getAttribute('class'));
        if ($classAttr === '') {
            return false;
        }

        return (bool) preg_match('/\bmc-[a-z0-9_-]+\b/i', $classAttr);
    }

    /**
     * Walk tbody/thead/tfoot → tr → td|th inside a presentation table,
     * parsing each cell's contents as semantic blocks.
     *
     * @param  array<string>  $skipClasses
     * @return array<int, array>
     */
    protected function descendPresentationTable(DOMNode $table, DOMDocument $dom, array $skipClasses = []): array
    {
        $blocks = [];

        foreach ($table->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            // tbody / thead / tfoot → recurse
            if (in_array($tag, ['tbody', 'thead', 'tfoot'], true)) {
                $nested = $this->descendPresentationTable($child, $dom, $skipClasses);
                $blocks = array_merge($blocks, $nested);
                continue;
            }

            // tr → walk cells
            if ($tag === 'tr') {
                foreach ($child->childNodes as $cell) {
                    if (!$cell instanceof DOMElement) {
                        continue;
                    }
                    $cellTag = strtolower($cell->nodeName);
                    if ($cellTag !== 'td' && $cellTag !== 'th') {
                        continue;
                    }
                    $cellBlocks = $this->parseSemanticSectionChildren($cell, $dom, $skipClasses);
                    $blocks     = array_merge($blocks, $cellBlocks);
                }
            }
        }

        return $blocks;
    }

    protected function innerHtml(?DOMNode $node): string
    {
        if (!$node) {
            return '';
        }

        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $node->ownerDocument?->saveHTML($child) ?? '';
        }

        return trim($html);
    }

    // ── Entity normalisation ──────────────────────────────────────────────────

    /**
     * Convert HTML5-only named entities (e.g. &check; ✓, &cross; ✗) to their
     * Unicode characters before handing the markup to libxml.  libxml only
     * knows the HTML 4 entity set; unknown named entity references cause it to
     * silently drop or double-escape the ampersand, which is what makes ticks
     * appear as literal "&check;" text.
     *
     * We deliberately skip the five XML/HTML4 structural entities (&amp;
     * &lt; &gt; &quot; &apos;) so they remain encoded in the output.
     */
    protected function normalizeHtmlEntities(string $html): string
    {
        return (string) preg_replace_callback('/&([a-zA-Z][a-zA-Z0-9]*);/', function (array $m): string {
            if (in_array($m[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true)) {
                return $m[0];
            }

            $decoded = html_entity_decode($m[0], ENT_HTML5 | ENT_QUOTES, 'UTF-8');

            return $decoded !== $m[0] ? $decoded : $m[0];
        }, $html);
    }

    protected function inlineClassBasedCss(string $html): string
    {
        if (!preg_match('/<style\b/i', $html)) {
            return $html;
        }

        try {
            $inliner = new CssToInlineStyles();
            $converted = $inliner->convert($html);

            if (is_string($converted) && trim($converted) !== '') {
                return $converted;
            }
        } catch (\Throwable) {
            // If CSS inlining fails, continue with the original HTML.
        }

        return $html;
    }

    protected function applySemanticClassFallbackStyles(DOMNode $container, string $sourceHtml): void
    {
        $fallbackStyles = [
            'wrap' => [
                'max-width' => '600px',
                'margin' => '0 auto',
                'padding' => '24px 12px',
            ],
            'card' => [
                'background' => '#ffffff',
                'border' => '1px solid #e5e7eb',
                'border-radius' => '16px',
                'padding' => '24px',
                'box-shadow' => '0 1px 2px rgba(15,23,42,0.08)',
            ],
            'header' => [
                'background' => 'linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%)',
                'padding' => '20px',
                'border-radius' => '12px',
                'margin-bottom' => '12px',
            ],
            'eyebrow' => [
                'font-size' => '12px',
                'text-transform' => 'uppercase',
                'letter-spacing' => '0.08em',
                'color' => '#bfdbfe',
                'margin-bottom' => '8px',
                'font-weight' => '600',
            ],
            'title' => [
                'font-size' => '30px',
                'line-height' => '1.2',
                'font-weight' => '700',
                'color' => '#ffffff',
            ],
            'content' => [
                'font-size' => '16px',
                'line-height' => '1.6',
                'color' => '#111827',
            ],
            'footer' => [
                'margin-top' => '20px',
                'font-size' => '12px',
                'color' => '#6b7280',
                'text-align' => 'center',
            ],
            'btn' => [
                'display' => 'inline-block',
                'background' => '#3b82f6',
                'color' => '#ffffff',
                'padding' => '12px 20px',
                'border-radius' => '8px',
                'text-decoration' => 'none',
                'font-weight' => '600',
            ],
        ];

        $stylesToApply = [];
        foreach ($fallbackStyles as $className => $declarations) {
            if (!$this->treeHasClass($container, $className)) {
                continue;
            }
            if ($this->sourceHtmlDefinesClassRule($sourceHtml, $className)) {
                continue;
            }

            $stylesToApply[$className] = $declarations;
        }

        if ($stylesToApply === []) {
            return;
        }

        $this->applyClassFallbacksRecursively($container, $stylesToApply);
    }

    protected function applyClassFallbacksRecursively(DOMNode $node, array $fallbackStyles): void
    {
        if ($node instanceof DOMElement) {
            foreach ($fallbackStyles as $className => $declarations) {
                if (!$this->elementHasClass($node, $className)) {
                    continue;
                }

                if ($className === 'btn') {
                    $this->applyButtonFallbackStyles($node, $declarations);
                    continue;
                }

                $this->applyInlineStyleFallback($node, $declarations);
            }
        }

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMNode) {
                $this->applyClassFallbacksRecursively($child, $fallbackStyles);
            }
        }
    }

    protected function applyButtonFallbackStyles(DOMElement $element, array $declarations): void
    {
        $style = (string) $element->getAttribute('style');
        $hasBackground = $this->extractCssProperty($style, 'background') !== null
            || $this->extractCssProperty($style, 'background-color') !== null;

        if ($hasBackground) {
            $this->applyInlineStyleFallback($element, $declarations);
            return;
        }

        $existingColor = strtolower((string) ($this->extractCssProperty($style, 'color') ?? ''));
        $normalizedColor = str_replace(' ', '', $existingColor);
        $forceColorWhite = $normalizedColor === ''
            || in_array($normalizedColor, ['#3b82f6', 'rgb(59,130,246)', 'rgba(59,130,246,1)'], true);

        $this->applyInlineStyleFallback($element, $declarations, $forceColorWhite ? ['color'] : []);
    }

    protected function elementHasClass(DOMElement $element, string $className): bool
    {
        $classAttribute = trim((string) $element->getAttribute('class'));
        if ($classAttribute === '') {
            return false;
        }

        $classes = preg_split('/\s+/', $classAttribute) ?: [];
        return in_array($className, $classes, true);
    }

    protected function treeHasClass(DOMNode $node, string $className): bool
    {
        if ($node instanceof DOMElement && $this->elementHasClass($node, $className)) {
            return true;
        }

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMNode && $this->treeHasClass($child, $className)) {
                return true;
            }
        }

        return false;
    }

    protected function sourceHtmlDefinesClassRule(string $html, string $className): bool
    {
        $pattern = '/\.' . preg_quote($className, '/') . '(?=[^A-Za-z0-9_-]|$)/i';
        return preg_match($pattern, $html) === 1;
    }

    protected function applyInlineStyleFallback(DOMElement $element, array $declarations, array $forceProperties = []): void
    {
        $parsed = $this->parseInlineStyleDeclarations((string) $element->getAttribute('style'));

        $normalizedForce = array_map('strtolower', $forceProperties);
        foreach ($declarations as $property => $value) {
            $propertyKey = strtolower(trim((string) $property));
            if ($propertyKey === '') {
                continue;
            }

            $shouldForce = in_array($propertyKey, $normalizedForce, true);
            if ($shouldForce || !array_key_exists($propertyKey, $parsed)) {
                $parsed[$propertyKey] = trim((string) $value);
            }
        }

        $element->setAttribute('style', $this->buildInlineStyleString($parsed));
    }

    protected function parseInlineStyleDeclarations(string $style): array
    {
        $declarations = [];
        foreach (explode(';', $style) as $segment) {
            $parts = explode(':', $segment, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $property = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if ($property === '' || $value === '') {
                continue;
            }

            $declarations[$property] = $value;
        }

        return $declarations;
    }

    protected function buildInlineStyleString(array $declarations): string
    {
        if ($declarations === []) {
            return '';
        }

        $parts = [];
        foreach ($declarations as $property => $value) {
            $parts[] = $property . ': ' . $value;
        }

        return implode('; ', $parts) . ';';
    }

    protected function resolveBaseUrl(DOMDocument $dom, ?string $sourceUrl): ?string
    {
        $baseHref = '';
        $baseNode = $dom->getElementsByTagName('base')->item(0);
        if ($baseNode instanceof DOMElement) {
            $baseHref = trim((string) $baseNode->getAttribute('href'));
        }

        if ($baseHref !== '') {
            return $this->normalizeBaseUrl($baseHref);
        }

        if (!is_string($sourceUrl)) {
            return null;
        }

        return $this->normalizeBaseUrl($sourceUrl);
    }

    protected function normalizeBaseUrl(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }

        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        return $trimmed;
    }

    protected function absolutizeDomAssetUrls(DOMNode $container, ?string $baseUrl): void
    {
        if (!is_string($baseUrl) || trim($baseUrl) === '') {
            return;
        }

        if ($container instanceof DOMElement) {
            $this->absolutizeElementAttributes($container, $baseUrl);
        }

        foreach ($container->childNodes as $child) {
            if ($child instanceof DOMElement || $child instanceof DOMNode) {
                $this->absolutizeDomAssetUrls($child, $baseUrl);
            }
        }
    }

    protected function absolutizeElementAttributes(DOMElement $element, string $baseUrl): void
    {
        foreach (['src', 'href', 'poster', 'data-src'] as $attribute) {
            if (!$element->hasAttribute($attribute)) {
                continue;
            }

            $current = trim((string) $element->getAttribute($attribute));
            if ($current === '') {
                continue;
            }

            $element->setAttribute($attribute, $this->absolutizeUrl($current, $baseUrl));
        }

        if ($element->hasAttribute('srcset')) {
            $rawSrcset = trim((string) $element->getAttribute('srcset'));
            if ($rawSrcset !== '') {
                $candidates = array_map('trim', explode(',', $rawSrcset));
                $resolved = [];
                foreach ($candidates as $candidate) {
                    if ($candidate === '') {
                        continue;
                    }

                    $parts = preg_split('/\s+/', $candidate, 2);
                    if (!is_array($parts) || $parts === []) {
                        continue;
                    }

                    $url = $this->absolutizeUrl($parts[0], $baseUrl);
                    $descriptor = $parts[1] ?? '';
                    $resolved[] = trim($url . ' ' . $descriptor);
                }

                if ($resolved !== []) {
                    $element->setAttribute('srcset', implode(', ', $resolved));
                }
            }
        }
    }

    protected function absolutizeUrl(string $url, string $baseUrl): string
    {
        $trimmed = trim($this->normalizeEncodedMergeTokenPlaceholders($url));
        if ($trimmed === '') {
            return $url;
        }

        if ($this->containsMergeTagPlaceholder($trimmed)) {
            return $trimmed;
        }

        if (
            str_starts_with($trimmed, '#') ||
            preg_match('/^(?:data|mailto|tel|sms|javascript):/i', $trimmed)
        ) {
            return $trimmed;
        }

        $parts = parse_url($trimmed);
        if (is_array($parts) && isset($parts['scheme'])) {
            return $trimmed;
        }

        $base = parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return $trimmed;
        }

        $scheme = $base['scheme'];
        $host = $base['host'];
        $port = isset($base['port']) ? ':' . $base['port'] : '';
        $origin = "{$scheme}://{$host}{$port}";

        if (str_starts_with($trimmed, '//')) {
            return $scheme . ':' . $trimmed;
        }

        if (str_starts_with($trimmed, '/')) {
            return $origin . $trimmed;
        }

        $basePath = (string) ($base['path'] ?? '/');
        if ($basePath === '') {
            $basePath = '/';
        }

        $directoryPath = str_ends_with($basePath, '/')
            ? $basePath
            : (dirname($basePath) === '\\' ? '/' : rtrim(dirname($basePath), '/') . '/');

        $resolvedPath = $this->normalizePath($directoryPath . $trimmed);

        return $origin . $resolvedPath;
    }

    protected function normalizeEncodedMergeTokenPlaceholders(string $value): string
    {
        return (string) preg_replace_callback(
            '/%7B%7B\s*([A-Za-z0-9_.-]+)\s*%7D%7D/i',
            static fn (array $m): string => '{{' . $m[1] . '}}',
            $value
        );
    }

    protected function containsMergeTagPlaceholder(string $value): bool
    {
        return preg_match('/\{\{\s*[A-Za-z0-9_.-]+\s*\}\}/', $value) === 1;
    }

    protected function extractHiddenPreheaderText(DOMNode $container): string
    {
        $candidate = $this->findHiddenPreheaderNode($container);
        if (!$candidate instanceof DOMElement) {
            return '';
        }

        $text = $this->normalizedNodeText($candidate);
        if ($text === '') {
            return '';
        }

        $parent = $candidate->parentNode;
        if ($parent instanceof DOMNode) {
            $parent->removeChild($candidate);
        }

        return $text;
    }

    protected function findHiddenPreheaderNode(DOMNode $container): ?DOMElement
    {
        $elements = [];
        $this->collectElementsInDocumentOrder($container, $elements, 32);

        foreach ($elements as $element) {
            if (!$this->isLikelyHiddenPreheaderElement($element)) {
                continue;
            }

            $text = $this->normalizedNodeText($element);
            if ($text === '' || strlen($text) > 320) {
                continue;
            }

            return $element;
        }

        return null;
    }

    /**
     * @param  array<int, DOMElement>  $elements
     */
    protected function collectElementsInDocumentOrder(DOMNode $node, array &$elements, int $limit): void
    {
        if (count($elements) >= $limit) {
            return;
        }

        if ($node instanceof DOMElement) {
            $elements[] = $node;
            if (count($elements) >= $limit) {
                return;
            }
        }

        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMNode) {
                continue;
            }

            $this->collectElementsInDocumentOrder($child, $elements, $limit);
            if (count($elements) >= $limit) {
                return;
            }
        }
    }

    protected function isLikelyHiddenPreheaderElement(DOMElement $element): bool
    {
        if ($element->getElementsByTagName('table')->length > 0 || $element->getElementsByTagName('img')->length > 0) {
            return false;
        }

        $classAttr = strtolower(trim((string) $element->getAttribute('class')));
        $hasPreheaderClass = $classAttr !== '' && preg_match('/(^|\s)(preheader|mc-preheader|email-preheader)(\s|$)/i', $classAttr) === 1;

        $styleRaw = strtolower((string) $element->getAttribute('style'));
        $style = str_replace(' ', '', $styleRaw);
        $hiddenByStyle = str_contains($style, 'display:none')
            || str_contains($style, 'visibility:hidden')
            || str_contains($style, 'mso-hide:all')
            || (str_contains($style, 'max-height:0') && str_contains($style, 'overflow:hidden'));

        $hiddenByAttribute = $element->hasAttribute('hidden');
        $ariaHidden = strtolower(trim((string) $element->getAttribute('aria-hidden'))) === 'true';

        return $hasPreheaderClass || $hiddenByStyle || $hiddenByAttribute || $ariaHidden;
    }

    protected function normalizePath(string $path): string
    {
        $query = '';
        $fragment = '';
        $pathOnly = $path;

        $fragmentPos = strpos($pathOnly, '#');
        if ($fragmentPos !== false) {
            $fragment = substr($pathOnly, $fragmentPos);
            $pathOnly = substr($pathOnly, 0, $fragmentPos);
        }

        $queryPos = strpos($pathOnly, '?');
        if ($queryPos !== false) {
            $query = substr($pathOnly, $queryPos);
            $pathOnly = substr($pathOnly, 0, $queryPos);
        }

        $segments = explode('/', $pathOnly);
        $normalized = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($normalized);
                continue;
            }
            $normalized[] = $segment;
        }

        return '/' . implode('/', $normalized) . $query . $fragment;
    }

    /**
     * @return array{string,string,string,string}
     */
    protected function expandPaddingShorthand(string $padding): array
    {
        $parts = preg_split('/\s+/', trim($padding)) ?: [];
        $parts = array_values(array_filter($parts, fn ($value) => $value !== ''));

        if ($parts === []) {
            return ['12px', '24px', '12px', '24px'];
        }

        if (count($parts) === 1) {
            return [$parts[0], $parts[0], $parts[0], $parts[0]];
        }

        if (count($parts) === 2) {
            return [$parts[0], $parts[1], $parts[0], $parts[1]];
        }

        if (count($parts) === 3) {
            return [$parts[0], $parts[1], $parts[2], $parts[1]];
        }

        return [$parts[0], $parts[1], $parts[2], $parts[3]];
    }

    protected function isLikelyFlatColor(string $value): bool
    {
        $trimmed = strtolower(trim($value));
        if ($trimmed === '') {
            return false;
        }

        if (preg_match('/^(#[0-9a-f]{3,8}|rgb[a]?\([^)]+\)|hsl[a]?\([^)]+\)|[a-z]+)$/i', $trimmed)) {
            return true;
        }

        return false;
    }

    protected function extractCssProperty(string $style, string $property): ?string
    {
        if (trim($style) === '') {
            return null;
        }

        $pattern = '/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)\s*(?:;|$)/i';
        if (!preg_match($pattern, $style, $matches)) {
            return null;
        }

        return trim($matches[1]);
    }
}
