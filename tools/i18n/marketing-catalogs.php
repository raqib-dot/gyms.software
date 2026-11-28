<?php

// Build translation work batches and materialize complete Laravel locale files.
$root = dirname(__DIR__, 2);
$work = $root.'/storage/app/marketing-translations';
@mkdir($work, 0777, true);
$manifestPath = $work.'/manifest.json';
$manifest = is_file($manifestPath) ? json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR) : [];
$bySource = [];
foreach ($manifest as $entry) {
    $bySource[$entry['source']] = $entry['id'];
}
$files = array_merge(glob($root.'/lang/en/*-feature.php'), glob($root.'/lang/en/*-solutions.php'), [$root.'/lang/en/features-index.php']);
foreach (['marketing-shell', 'marketing-ui', 'pricing-page', 'marketing-waitlist'] as $group) {
    if (is_file($root.'/lang/en/'.$group.'.php')) {
        $files[] = $root.'/lang/en/'.$group.'.php';
    }
}
$structural = ['id', 'icon', 'target', 'anchor', 'route', 'slug', 'image', 'name', 'initials'];
$walk = function (array $tree, string $file, array $path = []) use (&$walk, &$manifest, &$bySource, $structural): void {
    foreach ($tree as $key => $value) {
        $nextPath = [...$path, $key];
        if (is_array($value)) {
            $walk($value, $file, $nextPath);

            continue;
        }
        if (! is_string($value) || in_array($key, $structural, true) || ! preg_match('/[A-Za-z]/', $value)) {
            continue;
        }
        if (! isset($bySource[$value])) {
            $id = 't'.str_pad((string) (count($manifest) + 1), 4, '0', STR_PAD_LEFT);
            $manifest[] = ['id' => $id, 'source' => $value];
            $bySource[$value] = $id;
        }
    }
};
foreach ($files as $file) {
    $walk(require $file, basename($file));
}
file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

if (($argv[1] ?? 'export') === 'export') {
    foreach (array_chunk($manifest, 100) as $i => $entries) {
        $batch = array_column($entries, 'source', 'id');
        file_put_contents($work.'/source-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT).'.json', json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    echo count($manifest).' unique source strings in '.count($files).' catalogs, '.ceil(count($manifest) / 100).' batches'.PHP_EOL;
    exit;
}

$locale = $argv[2] ?? '';
$allowed = array_diff((require $root.'/config/localization.php')['supported_locales'], ['en']);
if (! in_array($locale, $allowed, true)) {
    throw new RuntimeException('Choose a configured non-English locale');
}
$translations = [];
foreach (glob($work.'/'.$locale.'/batch-*.json') as $batch) {
    $translations = array_replace($translations, json_decode(file_get_contents($batch), true, flags: JSON_THROW_ON_ERROR));
}
$missing = [];
$translate = function (array $tree) use (&$translate, $translations, $bySource, $structural, &$missing): array {
    foreach ($tree as $key => &$value) {
        if (is_array($value)) {
            $value = $translate($value);

            continue;
        }
        if (! is_string($value) || in_array($key, $structural, true) || ! preg_match('/[A-Za-z]/', $value)) {
            continue;
        }
        $id = $bySource[$value];
        if (! isset($translations[$id]) || ! is_string($translations[$id]) || trim($translations[$id]) === '') {
            $missing[$id] = $value;

            continue;
        }
        preg_match_all('/:[a-zA-Z][a-zA-Z0-9_]*/', $value, $sourceSlots);
        preg_match_all('/:[a-zA-Z][a-zA-Z0-9_]*/', $translations[$id], $targetSlots);
        sort($sourceSlots[0]);
        sort($targetSlots[0]);
        if ($sourceSlots[0] !== $targetSlots[0]) {
            throw new RuntimeException('Placeholder mismatch in '.$id.' for '.$value);
        }
        $value = $translations[$id];
    }

    return $tree;
};
$outputs = [];
$allMissing = [];
foreach ($files as $file) {
    $missing = [];
    $copy = $translate(require $file);
    $allMissing += $missing;
    if (! $missing) {
        $outputs[basename($file)] = $copy;
    }
}
if ($allMissing && ($argv[1] ?? '') !== 'partial') {
    echo $locale.': '.count($allMissing).' missing translations'.PHP_EOL;
    file_put_contents($work.'/'.$locale.'-missing.json', json_encode($allMissing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    exit(1);
}
foreach ($outputs as $name => $copy) {
    file_put_contents($root.'/lang/'.$locale.'/'.$name, "<?php\n\nreturn ".var_export($copy, true).";\n");
}
echo $locale.': wrote '.count($outputs).' complete locale catalogs'.PHP_EOL;
