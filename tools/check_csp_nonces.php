<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root.'/resources/views',
    FilesystemIterator::SKIP_DOTS,
));
$failures = [];

foreach ($iterator as $file) {
    if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
        continue;
    }

    $contents = file_get_contents($file->getPathname());
    if (! is_string($contents)) {
        $failures[] = $file->getPathname().': unreadable';

        continue;
    }

    preg_match_all('/<script\b[^>]*>/i', $contents, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$tag, $offset]) {
        if (str_contains($tag, '@cspNonce')) {
            continue;
        }

        $line = substr_count(substr($contents, 0, $offset), "\n") + 1;
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $failures[] = "{$relative}:{$line}: {$tag}";
    }
}

if ($failures !== []) {
    fwrite(STDERR, "Blade script tags missing @cspNonce:\n".implode("\n", $failures)."\n");
    exit(1);
}

fwrite(STDOUT, "All literal Blade script tags use @cspNonce.\n");
