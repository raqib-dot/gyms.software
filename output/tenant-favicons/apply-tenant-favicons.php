<?php

// Execute as the app owner from a private staging directory on the owning node.
$target = json_decode(file_get_contents(__DIR__.'/target.json'), true, 512, JSON_THROW_ON_ERROR);
$root = $target['root'];
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (config('cluster.node_id') !== $target['node'] || config('cluster.node_role') !== 'client') {
    throw new RuntimeException('Unexpected node identity.');
}
$assertGym = static function (App\Models\Gym $gym) use ($target): void {
    if ($gym->uuid !== $target['uuid'] || $gym->id !== $target['gym_id']
        || data_get($gym->settings, 'website.status') !== 'published'
        || App\Models\ServerNode::findOrFail($gym->server_node_id)->uuid !== $target['node']) {
        throw new RuntimeException('Unexpected gym identity or publication status.');
    }
};
$assertGym(App\Models\Gym::where('custom_domain', $target['domain'])->sole());
if (($argv[1] ?? '') === '--check') {
    echo 'Identity preflight passed for '.$target['domain'].PHP_EOL;
    exit(0);
}
$relative = '/storage/website/'.$target['gym_id'].'/branding/20260925';
foreach ($target['assets'] as $name => $hash) {
    if (hash_file('sha256', $root.'/public'.$relative.'/'.$name) !== $hash) {
        throw new RuntimeException('Public asset hash mismatch: '.$name);
    }
}
foreach ([16, 32, 180, 192, 512] as $size) {
    $dimensions = getimagesize($root.'/public'.$relative.'/favicon-'.$size.'x'.$size.'.png');
    if (! $dimensions || array_slice($dimensions, 0, 3) !== [$size, $size, IMAGETYPE_PNG]) {
        throw new RuntimeException('Invalid favicon dimensions.');
    }
}

Illuminate\Support\Facades\DB::transaction(function () use ($target, $relative, $assertGym) {
    $gym = App\Models\Gym::where('custom_domain', $target['domain'])->lockForUpdate()->sole();
    $assertGym($gym);
    $settings = $gym->settings ?? [];
    $backup = [
        'gym_uuid' => $gym->uuid,
        'domain' => $gym->custom_domain,
        'favicon_path_existed' => Illuminate\Support\Arr::has($settings, 'website.seo.favicon_path'),
        'favicon_path' => data_get($settings, 'website.seo.favicon_path'),
    ];
    $handle = fopen(__DIR__.'/favicon-before.json', 'x');
    if (! $handle) {
        throw new RuntimeException('Backup already exists; refusing reapplication.');
    }
    chmod(__DIR__.'/favicon-before.json', 0600);
    fwrite($handle, json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    fclose($handle);
    data_set($settings, 'website.seo.favicon_path', $relative);
    $gym->settings = $settings;
    $gym->save();
    $actual = $gym->fresh()->settings;
    if (data_get($actual, 'website.seo.favicon_path') !== $relative) {
        throw new RuntimeException('Saved favicon path differs from intended value.');
    }
    Illuminate\Support\Arr::forget($actual, 'website.seo.favicon_path');
    Illuminate\Support\Arr::forget($settings, 'website.seo.favicon_path');
    if ($actual != $settings) {
        throw new RuntimeException('Unrelated settings changed.');
    }
    echo json_encode([
        'domain' => $gym->custom_domain,
        'favicon_path' => $relative,
        'unrelated_settings_unchanged' => true,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
});
