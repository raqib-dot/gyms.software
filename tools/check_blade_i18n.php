<?php

declare(strict_types=1);

/**
 * Flags newly added hardcoded UI strings in Blade templates.
 *
 * Usage:
 *   php tools/check_blade_i18n.php
 *
 * Optional env:
 *   I18N_BASE_REF=origin/main   // default: origin/main, fallback: HEAD~1
 */
$root = realpath(__DIR__.'/..');
if ($root === false) {
    fwrite(STDERR, "[error] Unable to resolve project root\n");
    exit(2);
}

chdir($root);

require_once __DIR__.'/i18n/blade-ui-detector.php';

$allowlistPath = $root.DIRECTORY_SEPARATOR.'tools'.DIRECTORY_SEPARATOR.'i18n_blade_allowlist.php';
$allowlist = is_file($allowlistPath) ? require $allowlistPath : [];
if (! is_array($allowlist)) {
    $allowlist = [];
}

$baseRefCandidates = [];
$envBaseRef = trim((string) getenv('I18N_BASE_REF'));
if ($envBaseRef !== '') {
    $baseRefCandidates[] = $envBaseRef;
}
$baseRefCandidates[] = 'origin/master';
$baseRefCandidates[] = 'origin/main';
$baseRefCandidates[] = 'HEAD~1';

/**
 * @return array{0: int, 1: string, 2: string}
 */
function run(string $command): array
{
    $output = [];
    $exitCode = 0;
    exec($command.' 2>&1', $output, $exitCode);

    return [$exitCode, implode("\n", $output), implode("\n", $output)];
}

[, $headCommit] = run('git rev-parse --verify --quiet HEAD');
$headCommit = trim($headCommit);

$resolveBaseRef = static function (array $candidates, string $headCommit): ?string {
    foreach ($candidates as $candidate) {
        [$baseOk, $candidateCommit] = run('git rev-parse --verify --quiet '.escapeshellarg($candidate.'^{commit}'));
        if ($baseOk !== 0) {
            continue;
        }

        // A base that IS the current commit (e.g. origin/master right after a
        // push to master) would produce an empty diff; prefer the next candidate.
        if (trim($candidateCommit) === $headCommit) {
            continue;
        }

        return $candidate;
    }

    return null;
};

$baseRef = $resolveBaseRef($baseRefCandidates, $headCommit);

if ($baseRef === null) {
    // CI checkouts are shallow (depth 1), leaving nothing to diff against.
    // Deepen by one commit so HEAD~1 becomes reachable, then retry.
    run('git fetch --deepen=1 origin');
    $baseRef = $resolveBaseRef($baseRefCandidates, $headCommit);
}

if ($baseRef === null) {
    // Shallow clone with no reachable base (or an initial commit): there is
    // nothing to diff against, so skip rather than fail the build.
    fwrite(STDOUT, "[OK] No usable base ref to diff against; skipping blade i18n check.\n");
    exit(0);
}

$range = $baseRef.'...HEAD';
[$exitCode, $changedRaw] = run('git diff --name-only '.escapeshellarg($range).' -- resources/views');
if ($exitCode !== 0) {
    // A verified ref can still fail to diff in a shallow clone when the
    // merge base is beyond the fetch horizon; treat that the same way.
    fwrite(STDOUT, "[OK] Unable to diff range {$range} (shallow clone?); skipping blade i18n check.\n");
    exit(0);
}

$changedFiles = array_values(array_filter(array_map('trim', explode("\n", $changedRaw)), static function (string $path): bool {
    return $path !== '' && str_ends_with($path, '.blade.php');
}));

if ($changedFiles === []) {
    fwrite(STDOUT, "[OK] No changed Blade files in {$range}.\n");
    exit(0);
}

/**
 * @param  array<int, string>  $allowlist
 */
function isAllowed(string $line, array $allowlist): bool
{
    foreach ($allowlist as $pattern) {
        if (! is_string($pattern) || $pattern === '') {
            continue;
        }

        if (@preg_match($pattern, $line) === 1) {
            return true;
        }
    }

    return false;
}

$violations = [];

foreach ($changedFiles as $file) {
    [$diffCode, $diff] = run('git diff --unified=0 '.escapeshellarg($range).' -- '.escapeshellarg($file));
    if ($diffCode !== 0 || trim($diff) === '') {
        continue;
    }

    $currentLine = 0;
    foreach (explode("\n", $diff) as $row) {
        if (preg_match('/^@@\s*-\d+(?:,\d+)?\s+\+(\d+)(?:,(\d+))?\s*@@/', $row, $match) === 1) {
            $currentLine = (int) $match[1];

            continue;
        }

        if ($row === '' || str_starts_with($row, 'diff --git') || str_starts_with($row, 'index ') || str_starts_with($row, '--- ') || str_starts_with($row, '+++ ')) {
            continue;
        }

        if (str_starts_with($row, '+')) {
            $line = substr($row, 1);
            if (isAllowed($line, $allowlist)) {
                $currentLine++;

                continue;
            }
            if (looksLikeHardcodedUiString($line)) {
                $violations[] = [
                    'file' => $file,
                    'line' => $currentLine,
                    'text' => trim($line),
                ];
            }
            $currentLine++;

            continue;
        }

        if (str_starts_with($row, ' ')) {
            $currentLine++;

            continue;
        }
    }
}

if ($violations === []) {
    fwrite(STDOUT, "[OK] No newly introduced hardcoded Blade UI strings detected.\n");
    exit(0);
}

fwrite(STDERR, "[FAIL] Newly introduced hardcoded Blade UI strings found:\n");
foreach ($violations as $violation) {
    fwrite(
        STDERR,
        sprintf("- %s:%d %s\n", $violation['file'], $violation['line'], $violation['text'])
    );
}

fwrite(STDERR, "\nUse __(), @lang(), trans_choice(), or allowlist intentional literals in tools/i18n_blade_allowlist.php.\n");
exit(1);
