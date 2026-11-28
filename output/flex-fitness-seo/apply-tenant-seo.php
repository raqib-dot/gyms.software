<?php

// Run from the protected staging directory on the confirmed Flex Fitness node.
$root = '/home/manflexfitness/webapps/gym-node-man-flexfitness';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$metadata = json_decode(file_get_contents(__DIR__.'/metadata.json'), true, 512, JSON_THROW_ON_ERROR);
$gym = App\Models\Gym::where('custom_domain', 'flexfitnessgym.uk')->sole();
if ($gym->uuid !== 'a000d27b-3613-4929-a59a-13ea14606aee' || $gym->id !== 1) {
    throw new RuntimeException('Gym identity did not match; nothing changed.');
}
$imagePath = $root.'/public'.$metadata['image'];
$size = getimagesize($imagePath);
if (!$size || array_slice($size, 0, 3) !== [1200, 630, IMAGETYPE_JPEG]) {
    throw new RuntimeException('Expected public 1200 x 630 JPEG is missing.');
}

Illuminate\Support\Facades\DB::transaction(function () use ($gym, $metadata) {
    $locked = App\Models\Gym::whereKey($gym->id)->lockForUpdate()->firstOrFail();
    $settings = $locked->settings ?? [];
    $beforeSeo = data_get($settings, 'website.seo');
    $backup = __DIR__.'/seo-before.json';
    if (file_exists($backup)) {
        throw new RuntimeException('Backup already exists; refusing accidental reapplication.');
    }
    file_put_contents($backup, json_encode([
        'gym_uuid' => $locked->uuid,
        'domain' => $locked->custom_domain,
        'website_seo' => $beforeSeo,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    chmod($backup, 0600);
    $nextSeo = is_array($beforeSeo) ? $beforeSeo : [];
    foreach (['title', 'description', 'keywords'] as $key) {
        data_set($nextSeo, 'pages.home.'.$key, $metadata[$key]);
    }
    $nextSeo['image'] = $metadata['image'];
    $nextSeo['image_alt'] = $metadata['image_alt'];
    data_set($settings, 'website.seo', $nextSeo);
    $locked->settings = $settings;
    $locked->save();
});
echo json_encode([
    'domain' => $gym->custom_domain,
    'seo' => data_get($gym->fresh()->settings, 'website.seo'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
