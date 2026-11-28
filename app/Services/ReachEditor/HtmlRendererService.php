<?php
namespace App\Services\ReachEditor;

use Carbon\CarbonImmutable;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;
use Illuminate\Support\Facades\View;

class HtmlRendererService
{
    protected const MOBILE_BREAKPOINT = 620;

    public function __construct(protected LinkTypeService $linkTypes)
    {
    }

    public function render(array $design, bool $inlineStyles = true): string
    {
        $body = $design['body'] ?? [];
        $bodyValues = $body['values'] ?? [];
        $rows = $body['rows'] ?? [];

        $contentWidth = $bodyValues['contentWidth'] ?? '600px';
        $bgColor = $bodyValues['backgroundColor'] ?? '#f4f4f4';
        $fontFamily = $bodyValues['fontFamily'] ?? 'Arial, sans-serif';
        $linkColor = $bodyValues['linkColor'] ?? '#3b82f6';
        $preheader = $bodyValues['preheaderText'] ?? '';
        $direction = $bodyValues['direction'] ?? 'ltr';

        $rowsHtml = '';
        foreach ($rows as $row) {
            $rowsHtml .= $this->renderRow($row, $contentWidth);
        }

        $responsiveStyles = $this->buildResponsiveStyles($design);
        $webFonts = $this->buildFontImports($design);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en" dir="{$direction}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title></title>
{$webFonts}
<style>
  body { margin: 0; padding: 0; background-color: {$bgColor}; font-family: {$fontFamily}; }
  img { border: 0; outline: none; text-decoration: none; }
  a { color: {$linkColor}; }
  table { border-collapse: collapse; mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
  @media only screen and (max-width: 620px) {
    .mc-column { width: 100% !important; display: block !important; }
    .mc-hide-mobile { display: none !important; }
    .mc-stack-reverse { display: flex !important; flex-direction: column-reverse !important; }
  }
  .mc-hide-desktop { display: none !important; }
</style>
</head>
<body>
HTML;

        if ($preheader) {
            $html .= $this->renderHiddenPreheader((string) $preheader, (string) $bgColor);
        }

        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:' . $bgColor . ';">';
        $html .= $rowsHtml;
        $html .= '</table></body></html>';

        if ($inlineStyles) {
            $inliner = new CssToInlineStyles();
            $html = $inliner->convert($this->normalizeHtmlEntities($html));
        }

        if ($responsiveStyles !== '') {
            $html = str_replace('</head>', $responsiveStyles . '</head>', $html);
        }

        return $html;
    }

    protected function renderRow(array $row, string $contentWidth): string
    {
        $values = $row['values'] ?? [];
        $columns = $row['columns'] ?? [];
        $cells = $row['cells'] ?? [];
        $bgColor = $values['backgroundColor'] ?? '';
        $padding = $values['padding'] ?? '0px';
        $fullWidth = $values['fullWidth'] ?? false;
        $noStack = $values['noStackOnMobile'] ?? false;
        $reverseStack = $values['reverseStack'] ?? false;
        $rowClass = 'mc-row-' . $this->cssClassSegment((string) ($row['id'] ?? 'row'));

        $rowStyle = 'background-color:' . ($bgColor ?: 'transparent') . ';';
        $innerWidth = $fullWidth ? '100%' : $contentWidth;

        $colsHtml = '';
        $totalCells = array_sum($cells) ?: 12;
        foreach ($columns as $i => $column) {
            $cellCount = $cells[$i] ?? 12;
            $pct = round(($cellCount / $totalCells) * 100, 2);
            $colsHtml .= $this->renderColumn($column, $pct, $noStack);
        }

        $extraClass = $reverseStack ? ' mc-stack-reverse' : '';

        return <<<HTML
<tr>
  <td class="mc-row {$rowClass}" style="{$rowStyle}padding:{$padding};" align="center">
    <table role="presentation" width="{$innerWidth}" cellpadding="0" cellspacing="0" class="mc-row-inner{$extraClass}">
      <tr>
        {$colsHtml}
      </tr>
    </table>
  </td>
</tr>
HTML;
    }

    protected function renderColumn(array $column, float $pct, bool $noStack): string
    {
        $values = $column['values'] ?? [];
        $blocks = $column['blocks'] ?? [];
        $bgColor = $values['backgroundColor'] ?? '';
        $padding = $values['padding'] ?? '0px';
        $valign = $values['verticalAlign'] ?? 'top';

        $style = 'vertical-align:' . $valign . ';';
        if ($bgColor) $style .= 'background-color:' . $bgColor . ';';
        if ($padding) $style .= 'padding:' . $padding . ';';

        $stackClass = $noStack ? '' : ' mc-column';

        $blocksHtml = '';
        foreach ($blocks as $block) {
            $blocksHtml .= $this->renderBlock($block);
        }

        return '<td class="mc-col' . $stackClass . '" width="' . $pct . '%" style="' . $style . '">' . $blocksHtml . '</td>';
    }

    protected function renderBlock(array $block): string
    {
        $type = $block['type'] ?? 'text';
        $values = $block['values'] ?? [];

        $hideDesktop = $values['hideOnDesktop'] ?? false;
        $hideMobile = $values['hideOnMobile'] ?? false;
        $condition = $values['displayCondition'] ?? null;
        $blockClass = 'mc-block-' . $this->cssClassSegment((string) ($block['id'] ?? 'block'));

        $style = '';
        if ($hideDesktop) $style .= 'display:none;';

        $mobileClass = $hideMobile ? ' mc-hide-mobile' : '';

        $inner = $this->renderBlockWithBlade($type, $values) ?? match ($type) {
            'text'    => $this->renderTextBlock($values),
            'heading' => $this->renderHeadingBlock($values),
            'image'   => $this->renderImageBlock($values),
            'button'  => $this->renderButtonBlock($values),
            'divider' => $this->renderDividerBlock($values),
            'spacer'  => $this->renderSpacerBlock($values),
            'html'    => $values['html'] ?? '',
            'social'  => $this->renderSocialBlock($values),
            'video'   => $this->renderVideoBlock($values),
            'menu'    => $this->renderMenuBlock($values),
            'list'    => $this->renderListBlock($values),
            'timer'   => $this->renderTimerBlock($values),
            default   => $this->renderTextBlock($values),
        };

        $padding = $values['containerPadding'] ?? '10px';
        $wrapper = '<div class="mc-block ' . $blockClass . $mobileClass . '"' . ($style ? ' style="' . $style . '"' : '') . '>';
        $wrapper .= '<div class="mc-block-inner" style="padding:' . $padding . ';">' . $inner . '</div>';
        $wrapper .= '</div>';

        if ($condition) {
            $wrapper = ($condition['before'] ?? '') . $wrapper . ($condition['after'] ?? '');
        }

        return $wrapper;
    }

    protected function buildResponsiveStyles(array $design): string
    {
        $body = $design['body'] ?? [];
        $rows = $body['rows'] ?? [];
        $rules = [];

        foreach ($rows as $row) {
            $rowRule = $this->buildRowResponsiveRule($row);
            if ($rowRule !== null) {
                $rules[] = $rowRule;
            }

            foreach (($row['columns'] ?? []) as $column) {
                foreach (($column['blocks'] ?? []) as $block) {
                    $blockRule = $this->buildBlockResponsiveRule($block);
                    if ($blockRule !== null) {
                        $rules[] = $blockRule;
                    }
                }
            }
        }

        if ($rules === []) {
            return '';
        }

        return "<style id=\"mc-responsive-styles\">\n  @media only screen and (max-width: " . self::MOBILE_BREAKPOINT . "px) {\n    " . implode("\n    ", $rules) . "\n  }\n</style>";
    }

    protected function buildRowResponsiveRule(array $row): ?string
    {
        $values = $row['values'] ?? [];
        $mobile = $values['mobile'] ?? [];

        if (!is_array($mobile) || $mobile === []) {
            return null;
        }

        $declarations = [];
        if (array_key_exists('backgroundColor', $mobile) && $mobile['backgroundColor'] !== null && $mobile['backgroundColor'] !== '') {
            $declarations[] = 'background-color:' . $mobile['backgroundColor'] . ' !important;';
        }
        if (array_key_exists('padding', $mobile) && $mobile['padding'] !== null && $mobile['padding'] !== '') {
            $declarations[] = 'padding:' . $mobile['padding'] . ' !important;';
        }

        if ($declarations === []) {
            return null;
        }

        $rowClass = 'mc-row-' . $this->cssClassSegment((string) ($row['id'] ?? 'row'));
        return 'td.' . $rowClass . ' { ' . implode(' ', $declarations) . ' }';
    }

    protected function buildBlockResponsiveRule(array $block): ?string
    {
        $values = $block['values'] ?? [];
        $mobile = $values['mobile'] ?? [];

        if (!is_array($mobile) || $mobile === []) {
            return null;
        }

        if (!array_key_exists('containerPadding', $mobile) || $mobile['containerPadding'] === null || $mobile['containerPadding'] === '') {
            return null;
        }

        $blockClass = 'mc-block-' . $this->cssClassSegment((string) ($block['id'] ?? 'block'));
        return '.' . $blockClass . ' .mc-block-inner { padding:' . $mobile['containerPadding'] . ' !important; }';
    }

    protected function cssClassSegment(string $value): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]+/', '-', $value) ?? $value;
        $safe = trim($safe, '-');

        return $safe !== '' ? $safe : 'item';
    }

    protected function renderTextBlock(array $v): string
    {
        return $v['html'] ?? '<p></p>';
    }

    protected function renderBlockWithBlade(string $type, array $values): ?string
    {
        $supported = [
            'text',
            'heading',
            'image',
            'button',
            'divider',
            'spacer',
            'social',
            'html',
        ];

        if (!in_array($type, $supported, true)) {
            return null;
        }

        $view = 'reach.editor.blocks.' . $type;
        if (!View::exists($view)) {
            return null;
        }

        return View::make($view, ['values' => $this->normalizeBladeValues($type, $values)])->render();
    }

    protected function normalizeBladeValues(string $type, array $values): array
    {
        if ($type === 'button') {
            $values['href'] = $this->resolveLink(
                $values['linkType'] ?? null,
                $values['linkValue'] ?? ($values['href'] ?? ''),
                '#'
            );
        }

        if ($type === 'social') {
            $icons = $values['icons'] ?? [];
            if (is_array($icons)) {
                foreach ($icons as $index => $icon) {
                    if (!is_array($icon)) {
                        continue;
                    }

                    $icon['href'] = $this->resolveLink(
                        $icon['linkType'] ?? null,
                        $icon['linkValue'] ?? ($icon['href'] ?? ''),
                        '#'
                    );
                    $icons[$index] = $icon;
                }
                $values['icons'] = $icons;
            }
        }

        if ($type === 'image') {
            $link = $values['link'] ?? null;
            if (is_array($link)) {
                $link['href'] = $this->resolveLink(
                    $link['type'] ?? null,
                    $link['value'] ?? ($link['href'] ?? ''),
                    ''
                );
                $values['link'] = $link;
            }
        }

        return $values;
    }

    protected function renderHeadingBlock(array $v): string
    {
        $level = $v['level'] ?? 'h2';
        $text = htmlspecialchars($v['text'] ?? '');
        $size = $v['fontSize'] ?? '28px';
        $color = $v['color'] ?? '#000000';
        $align = $v['align'] ?? 'left';
        return "<{$level} style=\"font-size:{$size};color:{$color};text-align:{$align};margin:0;\">{$text}</{$level}>";
    }

    protected function renderImageBlock(array $v): string
    {
        $src = htmlspecialchars($v['src'] ?? '');
        $alt = htmlspecialchars($v['alt'] ?? '');
        $width = $v['width'] ?? '100%';
        $align = $v['align'] ?? 'center';
        $radius = $v['borderRadius'] ?? '0px';
        $link = $v['link'] ?? [];

        $img = "<img src=\"{$src}\" alt=\"{$alt}\" width=\"{$width}\" style=\"border-radius:{$radius};max-width:100%;display:block;\" />";

        $href = $this->resolveLink(
            is_array($link) ? ($link['type'] ?? null) : null,
            is_array($link) ? ($link['value'] ?? ($link['href'] ?? '')) : '',
            ''
        );

        if ($href !== '') {
            $target = is_array($link) ? ($link['target'] ?? '_blank') : '_blank';
            $safeHref = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
            $img = "<a href=\"{$safeHref}\" target=\"{$target}\">{$img}</a>";
        }

        return "<div style=\"text-align:{$align};\">{$img}</div>";
    }

    protected function renderButtonBlock(array $v): string
    {
        $text = htmlspecialchars($v['text'] ?? 'Click Here');
        $href = htmlspecialchars(
            $this->resolveLink(
                $v['linkType'] ?? null,
                $v['linkValue'] ?? ($v['href'] ?? ''),
                '#'
            ),
            ENT_QUOTES,
            'UTF-8'
        );
        $target = $v['target'] ?? '_blank';
        $bg = $v['backgroundColor'] ?? '#3b82f6';
        $color = $v['textColor'] ?? '#ffffff';
        $radius = $v['borderRadius'] ?? '4px';
        $pTop = $v['paddingTop'] ?? '12px';
        $pBottom = $v['paddingBottom'] ?? '12px';
        $pLeft = $v['paddingLeft'] ?? '24px';
        $pRight = $v['paddingRight'] ?? '24px';
        $align = $v['align'] ?? 'center';

        $btnStyle = "display:inline-block;background-color:{$bg};color:{$color};border-radius:{$radius};padding:{$pTop} {$pRight} {$pBottom} {$pLeft};text-decoration:none;font-weight:bold;";

        return "<div style=\"text-align:{$align};\"><a href=\"{$href}\" target=\"{$target}\" style=\"{$btnStyle}\">{$text}</a></div>";
    }

    protected function renderDividerBlock(array $v): string
    {
        $color = $v['color'] ?? '#e5e7eb';
        $thickness = $v['thickness'] ?? '1px';
        $width = $v['width'] ?? '100%';
        $style = $v['style'] ?? 'solid';
        return "<hr style=\"border:none;border-top:{$thickness} {$style} {$color};width:{$width};margin:0 auto;\" />";
    }

    protected function renderSpacerBlock(array $v): string
    {
        $height = $v['height'] ?? '20px';
        return "<div style=\"height:{$height};line-height:{$height};\">&nbsp;</div>";
    }

    protected function renderSocialBlock(array $v): string
    {
        $icons = $v['icons'] ?? [];
        $size = $v['size'] ?? '32px';
        $spacing = $v['spacing'] ?? '8px';
        $align = $v['align'] ?? 'center';

        $networkColors = [
            'facebook' => '#1877F2', 'twitter' => '#1DA1F2', 'x' => '#000000',
            'instagram' => '#E1306C', 'linkedin' => '#0A66C2', 'youtube' => '#FF0000',
            'pinterest' => '#E60023', 'tiktok' => '#000000',
        ];

        $iconsHtml = '';
        foreach ($icons as $icon) {
            $network = $icon['network'] ?? 'link';
            $href = htmlspecialchars(
                $this->resolveLink(
                    $icon['linkType'] ?? null,
                    $icon['linkValue'] ?? ($icon['href'] ?? ''),
                    '#'
                ),
                ENT_QUOTES,
                'UTF-8'
            );
            $bg = $networkColors[$network] ?? '#888888';
            $label = ucfirst($network);
            $iconsHtml .= "<a href=\"{$href}\" target=\"_blank\" style=\"display:inline-block;margin:0 {$spacing};text-decoration:none;\"><span style=\"display:inline-block;width:{$size};height:{$size};background:{$bg};border-radius:50%;line-height:{$size};text-align:center;color:#fff;font-size:14px;font-weight:bold;\">{$label[0]}</span></a>";
        }

        return "<div style=\"text-align:{$align};\">{$iconsHtml}</div>";
    }

    protected function renderVideoBlock(array $v): string
    {
        $url = htmlspecialchars($v['url'] ?? '');
        $thumb = htmlspecialchars($v['thumbnailSrc'] ?? '');
        $alt = htmlspecialchars($v['alt'] ?? 'Watch video');

        if (!$url) return '';

        if ($thumb) {
            return "<div style=\"text-align:center;\"><a href=\"{$url}\" target=\"_blank\"><img src=\"{$thumb}\" alt=\"{$alt}\" style=\"max-width:100%;\" /></a></div>";
        }
        return "<div style=\"text-align:center;\"><a href=\"{$url}\" target=\"_blank\" style=\"color:#3b82f6;\">{$alt}</a></div>";
    }

    protected function renderMenuBlock(array $v): string
    {
        $items = $v['items'] ?? [];
        $separator = $v['separator'] ?? '|';
        $color = $v['color'] ?? '#3b82f6';
        $align = $v['align'] ?? 'center';

        $parts = [];
        foreach ($items as $item) {
            $label = htmlspecialchars($item['label'] ?? '');
            $href = htmlspecialchars(
                $this->resolveLink(
                    $item['linkType'] ?? null,
                    $item['linkValue'] ?? ($item['href'] ?? ''),
                    '#'
                ),
                ENT_QUOTES,
                'UTF-8'
            );
            $parts[] = "<a href=\"{$href}\" style=\"color:{$color};text-decoration:none;\">{$label}</a>";
        }

        $sep = " <span style=\"color:#888;\">{$separator}</span> ";
        return "<div style=\"text-align:{$align};\">" . implode($sep, $parts) . "</div>";
    }

    protected function renderListBlock(array $v): string
    {
        $items = $v['items'] ?? [];
        $type = $v['listType'] ?? 'ul';
        $color = $v['color'] ?? '#000000';

        $itemsHtml = '';
        foreach ($items as $item) {
            $itemsHtml .= '<li style="color:' . $color . ';margin-bottom:4px;">' . htmlspecialchars($item) . '</li>';
        }

        return "<{$type} style=\"padding-left:20px;margin:0;\">{$itemsHtml}</{$type}>";
    }

    protected function renderTimerBlock(array $v): string
    {
        $deadlineRaw = trim((string)($v['deadline'] ?? ''));
        $timezoneRaw = trim((string)($v['timezone'] ?? 'UTC'));
        $timezone = $timezoneRaw !== '' ? $timezoneRaw : 'UTC';
        $align = $v['align'] ?? 'center';

        $labels = $v['labels'] ?? ['Days', 'Hours', 'Mins', 'Secs'];
        if (!is_array($labels)) {
            $labels = ['Days', 'Hours', 'Mins', 'Secs'];
        }
        $labels = array_values($labels);
        $labels = array_pad(array_slice($labels, 0, 4), 4, '');

        if ($deadlineRaw === '') {
            return '<div style="text-align:' . $align . ';font-size:12px;color:#6b7280;">Set a timer deadline.</div>';
        }

        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }

        try {
            $target = CarbonImmutable::parse($deadlineRaw, $tz);
        } catch (\Throwable) {
            return '<div style="text-align:' . $align . ';font-size:12px;color:#6b7280;">Invalid timer deadline.</div>';
        }

        $now = CarbonImmutable::now($target->getTimezone());
        $seconds = max(0, $now->diffInSeconds($target, false));

        $days = intdiv($seconds, 86400);
        $seconds -= ($days * 86400);
        $hours = intdiv($seconds, 3600);
        $seconds -= ($hours * 3600);
        $mins = intdiv($seconds, 60);
        $secs = $seconds - ($mins * 60);

        $segments = [
            [(string)$days, $labels[0] ?: 'Days'],
            [str_pad((string)$hours, 2, '0', STR_PAD_LEFT), $labels[1] ?: 'Hours'],
            [str_pad((string)$mins, 2, '0', STR_PAD_LEFT), $labels[2] ?: 'Mins'],
            [str_pad((string)$secs, 2, '0', STR_PAD_LEFT), $labels[3] ?: 'Secs'],
        ];

        $cells = '';
        foreach ($segments as [$value, $label]) {
            $cells .= '<td style="padding:0 4px;">'
                . '<table role="presentation" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;border-radius:10px;background:#f8fafc;width:100%;">'
                . '<tr><td style="padding:8px 6px;text-align:center;">'
                . '<div style="font-size:22px;line-height:1.1;font-weight:700;color:#111827;">' . htmlspecialchars($value) . '</div>'
                . '<div style="margin-top:3px;color:#6b7280;font-size:11px;line-height:1.2;text-transform:uppercase;letter-spacing:0.3px;">' . htmlspecialchars($label) . '</div>'
                . '</td></tr></table></td>';
        }

        $endsText = htmlspecialchars($target->format('Y-m-d H:i') . ' ' . $timezone);

        return '<div style="text-align:' . $align . ';">'
            . '<table role="presentation" align="' . $align . '" cellpadding="0" cellspacing="0" style="margin:0 auto;"><tr>'
            . $cells
            . '</tr></table>'
            . '<div style="margin-top:8px;color:#777169;font-size:12px;line-height:1.3;">Ends ' . $endsText . '</div>'
            . '</div>';
    }

    protected function resolveLink(mixed $type, mixed $value, string $fallback): string
    {
        $typeKey = is_string($type) && trim($type) !== '' ? trim($type) : null;

        if (is_array($value)) {
            $valueType = is_string($value['type'] ?? null) ? $value['type'] : $typeKey;
            $valueRaw = $value['value'] ?? ($value['href'] ?? '');

            return $this->linkTypes->resolve($valueType, $valueRaw, $fallback);
        }

        $raw = trim((string) ($value ?? ''));
        if ($typeKey === null && $raw !== '') {
            return $raw;
        }

        return $this->linkTypes->resolve($typeKey, $raw, $fallback);
    }

    /**
     * Convert HTML5-only named entities (e.g. &check;, &cross;) to their
     * Unicode equivalents so libxml (used inside CssToInlineStyles) does not
     * mangle them.  The five structural XML entities are left as-is.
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

    protected function buildFontImports(array $design): string
    {
        // Google Fonts auto-detection from fontFamily value
        $fontFamily = $design['body']['values']['fontFamily'] ?? '';
        if (str_contains($fontFamily, 'Google:')) {
            $fontName = str_replace('Google:', '', $fontFamily);
            return '<link href="https://fonts.googleapis.com/css2?family=' . urlencode($fontName) . '&display=swap" rel="stylesheet">';
        }
        return '';
    }

    protected function renderHiddenPreheader(string $preheader, string $backgroundColor): string
    {
        $safePreheader = htmlspecialchars($preheader, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $style = 'display:none !important;visibility:hidden;opacity:0;color:transparent;'
            . 'height:0;width:0;max-height:0;max-width:0;overflow:hidden;mso-hide:all;'
            . 'font-size:1px;line-height:1px;';

        // Extra filler text helps keep the body preview clean in clients that
        // concatenate visible snippets from early body content.
        $filler = str_repeat('&nbsp;&zwnj;', 12);

        return '<div style="' . $style . 'background-color:' . $backgroundColor . ';">' . $safePreheader . '</div>'
            . '<div style="' . $style . 'background-color:' . $backgroundColor . ';" aria-hidden="true">' . $filler . '</div>';
    }
}
