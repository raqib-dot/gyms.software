<?php

declare(strict_types=1);

/**
 * tools/check_views.php
 *
 * Fails fast if any controller references a Blade view that does not exist.
 *
 * Usage:
 *   php tools/check_views.php
 */

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "[error] Unable to resolve project root\n");
    exit(2);
}

$controllersDir = $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Http' . DIRECTORY_SEPARATOR . 'Controllers';
$viewsDir = $root . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'views';

if (!is_dir($controllersDir)) {
    fwrite(STDERR, "[error] Controllers directory not found: {$controllersDir}\n");
    exit(2);
}
if (!is_dir($viewsDir)) {
    fwrite(STDERR, "[error] Views directory not found: {$viewsDir}\n");
    exit(2);
}

$missing = []; // viewName => [files]
$checked = 0;

$iter = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($controllersDir, FilesystemIterator::SKIP_DOTS)
);

foreach ($iter as $fileInfo) {
    /** @var SplFileInfo $fileInfo */
    if (!$fileInfo->isFile()) {
        continue;
    }

    $path = $fileInfo->getPathname();
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
        continue;
    }

    $code = @file_get_contents($path);
    if ($code === false) {
        fwrite(STDERR, "[warn] Unable to read: {$path}\n");
        continue;
    }

    // Match: view('foo.bar') or view("foo.bar")
    // We only validate literal string view names.
    if (!preg_match_all('/\bview\s*\(\s*[\'\"]([^\'\"]+)[\'\"]/m', $code, $m)) {
        continue;
    }

    foreach ($m[1] as $viewName) {
        $viewName = trim($viewName);
        if ($viewName === '') {
            continue;
        }

        // Skip namespaced views (e.g. mail::message, pagination::bootstrap-5)
        if (str_contains($viewName, '::')) {
            continue;
        }

        $checked++;

        $viewPath = $viewsDir . DIRECTORY_SEPARATOR . str_replace('.', DIRECTORY_SEPARATOR, $viewName) . '.blade.php';
        if (!is_file($viewPath)) {
            $missing[$viewName] ??= [];
            $missing[$viewName][] = $path;
        }
    }
}

if (!empty($missing)) {
    fwrite(STDERR, "[FAIL] Missing Blade views referenced by controllers:\n");

    ksort($missing);
    foreach ($missing as $view => $files) {
        $files = array_values(array_unique($files));
        sort($files);
        fwrite(STDERR, "- {$view}\n");
        foreach ($files as $f) {
            // Print relative-ish paths when possible
            $rel = str_starts_with($f, $root . DIRECTORY_SEPARATOR) ? substr($f, strlen($root) + 1) : $f;
            fwrite(STDERR, "    - {$rel}\n");
        }
    }

    fwrite(STDERR, "\nHint: create the missing Blade files under resources/views/ (dot notation => folders).\n");
    exit(1);
}

fwrite(STDOUT, "[OK] View reference check passed ({$checked} literal view() references checked).\n");
exit(0);
