<?php

declare(strict_types=1);

function looksLikeHardcodedUiString(string $line): bool
{
    // Match only the directive and its balanced expression, respecting quoted
    // parentheses. Do not consume adjacent HTML or escaped @@ directives.
    $directivePattern = <<<'REGEX'
/(?<![\w@])@[a-zA-Z_]\w*(?:[ \t]*(\((?:[^()'"]++|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|(?1))*\)))?/
REGEX;

    // Blade PHP helpers may return HTML assembled around escaped translations.
    // Mask only the translated expression, keeping any literal prefix/suffix.
    $translatedConcatenationPattern = <<<'REGEX'
/(?<quote>['"])\s*\.\s*e\(\s*(?:__|trans|trans_choice)(?<args>\((?:[^()'"]++|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|(?&args))*\))\s*\)\s*\.\s*\k<quote>/
REGEX;

    // PHP expressions are not literal HTML. Remove just those spans, leaving
    // adjacent text and attribute values visible to the checks below.
    $line = preg_replace([
        '/{{--.*?--}}/s',
        '/{{.*?}}|{!!.*?!!}/s',
        $directivePattern,
        '/<\?php.*?\?>/s',
        $translatedConcatenationPattern,
    ], '', $line) ?? $line;

    // Entity names for icons and punctuation (for example &mdash;) are not
    // words. Retain entities that represent letters so literal copy is checked.
    $line = preg_replace_callback('/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', static function (array $match): string {
        $decoded = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_match('/\p{L}/u', $decoded) === 1 ? $match[0] : '';
    }, $line) ?? $line;

    $checks = [
        // Text nodes: >Hello<
        '/>\s*[^<]*[A-Za-z][^<]*\s*</',
        // Unbound labels, including component attributes such as image-alt.
        // A leading colon binds a PHP expression, including its array keys.
        '/(?<![\w:-])(?:[\w-]+-)?(?:aria-label|placeholder|title|alt)\s*=\s*(?:"[^"]*[A-Za-z][^"]*"|\'[^\']*[A-Za-z][^\']*\')/',
        // JS text literals in changed blade scripts.
        '/\b(?:textContent|innerText)\s*=\s*["\'][^"\']*[A-Za-z][^"\']*["\']/',
    ];

    foreach ($checks as $pattern) {
        if (preg_match($pattern, $line) === 1) {
            return true;
        }
    }

    return false;
}
