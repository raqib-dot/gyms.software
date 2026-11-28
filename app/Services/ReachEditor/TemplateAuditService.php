<?php

namespace App\Services\ReachEditor;

class TemplateAuditService
{
    /**
     * @return array{
     *   summary: array{total:int, blocking:int, warning:int, info:int},
     *   issues: array<int, array{
     *     code:string,
     *     severity:'blocking'|'warning'|'info',
     *     message:string,
     *     path:string
     *   }>
     * }
     */
    public function audit(array $design, ?string $subject = null): array
    {
        $issues = [];

        $subjectText = trim((string) ($subject ?? ''));
        if ($subjectText === '') {
            $issues[] = $this->issue(
                'subject_missing',
                'blocking',
                'Missing subject line.',
                'subject'
            );
        }

        $preheader = trim((string) ($design['body']['values']['preheaderText'] ?? ''));
        if ($preheader === '') {
            $issues[] = $this->issue(
                'preheader_missing',
                'warning',
                'Missing preheader text.',
                'body.values.preheaderText'
            );
        }

        foreach (($design['body']['rows'] ?? []) as $rowIndex => $row) {
            foreach (($row['columns'] ?? []) as $columnIndex => $column) {
                foreach (($column['blocks'] ?? []) as $blockIndex => $block) {
                    $this->auditBlock(
                        $issues,
                        $block,
                        "body.rows.{$rowIndex}.columns.{$columnIndex}.blocks.{$blockIndex}"
                    );
                }
            }
        }

        usort($issues, function (array $a, array $b): int {
            $rank = ['blocking' => 0, 'warning' => 1, 'info' => 2];
            return ($rank[$a['severity']] ?? 99) <=> ($rank[$b['severity']] ?? 99);
        });

        $summary = [
            'total' => count($issues),
            'blocking' => count(array_filter($issues, fn(array $issue) => $issue['severity'] === 'blocking')),
            'warning' => count(array_filter($issues, fn(array $issue) => $issue['severity'] === 'warning')),
            'info' => count(array_filter($issues, fn(array $issue) => $issue['severity'] === 'info')),
        ];

        return [
            'summary' => $summary,
            'issues' => $issues,
        ];
    }

    protected function auditBlock(array &$issues, array $block, string $basePath): void
    {
        $type = $block['type'] ?? '';
        $values = $block['values'] ?? [];

        if ($type === 'image') {
            $src = trim((string) ($values['src'] ?? ''));
            $alt = trim((string) ($values['alt'] ?? ''));
            if ($src !== '' && $alt === '') {
                $issues[] = $this->issue(
                    'image_alt_missing',
                    'warning',
                    'Image is missing alt text.',
                    "{$basePath}.values.alt"
                );
            }

            $imageLink = trim((string) ($values['link']['href'] ?? ''));
            if ($imageLink !== '') {
                $this->appendLinkIssue($issues, $imageLink, "{$basePath}.values.link.href");
            }
        }

        if ($type === 'button') {
            $this->appendLinkIssue($issues, (string) ($values['href'] ?? ''), "{$basePath}.values.href");
        }

        if ($type === 'menu') {
            foreach (($values['items'] ?? []) as $itemIndex => $item) {
                $this->appendLinkIssue(
                    $issues,
                    (string) ($item['href'] ?? ''),
                    "{$basePath}.values.items.{$itemIndex}.href"
                );
            }
        }

        if ($type === 'social') {
            foreach (($values['icons'] ?? []) as $iconIndex => $icon) {
                $this->appendLinkIssue(
                    $issues,
                    (string) ($icon['href'] ?? ''),
                    "{$basePath}.values.icons.{$iconIndex}.href"
                );
            }
        }

        if ($type === 'form') {
            $this->appendLinkIssue($issues, (string) ($values['action'] ?? ''), "{$basePath}.values.action");
        }
    }

    protected function appendLinkIssue(array &$issues, string $url, string $path): void
    {
        $linkIssue = $this->validateLink($url);
        if ($linkIssue === null) {
            return;
        }

        $issues[] = $this->issue($linkIssue['code'], $linkIssue['severity'], $linkIssue['message'], $path);
    }

    /**
     * @return array{code:string, severity:'blocking'|'warning'|'info', message:string}|null
     */
    protected function validateLink(string $url): ?array
    {
        $trimmed = trim($url);

        if ($trimmed === '') {
            return [
                'code' => 'link_missing',
                'severity' => 'blocking',
                'message' => 'Link is missing a destination URL.',
            ];
        }

        if ($trimmed === '#') {
            return [
                'code' => 'link_placeholder',
                'severity' => 'warning',
                'message' => 'Link uses placeholder "#".',
            ];
        }

        if (preg_match('/\s/', $trimmed) === 1) {
            return [
                'code' => 'link_invalid',
                'severity' => 'blocking',
                'message' => 'Link contains whitespace and is not a valid URL.',
            ];
        }

        if (str_contains($trimmed, '{{') && str_contains($trimmed, '}}')) {
            return null;
        }

        if (preg_match('#^(https?://|mailto:|tel:|sms:)#i', $trimmed) === 1) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return [
                'code' => 'link_relative',
                'severity' => 'warning',
                'message' => 'Link is relative; verify it resolves correctly in email clients.',
            ];
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
            return null;
        }

        return [
            'code' => 'link_invalid',
            'severity' => 'blocking',
            'message' => 'Link is not a valid URL.',
        ];
    }

    /**
     * @param 'blocking'|'warning'|'info' $severity
     * @return array{code:string, severity:'blocking'|'warning'|'info', message:string, path:string}
     */
    protected function issue(string $code, string $severity, string $message, string $path): array
    {
        return [
            'code' => $code,
            'severity' => $severity,
            'message' => $message,
            'path' => $path,
        ];
    }
}

