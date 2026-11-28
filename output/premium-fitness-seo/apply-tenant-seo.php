<?php

// Run only from the private staging directory on the confirmed UK London node.
$root = '/home/uklondon1/webapps/gym-node-uk-london-1';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$expectedNode = '44a55648-036b-46ea-8236-baeb35311ded';
if (config('cluster.node_id') !== $expectedNode || config('cluster.node_role') !== 'client') {
    throw new RuntimeException('Not the confirmed tenant node.');
}
$layout = file_get_contents($root.'/resources/views/tenant/templates/layout.blade.php');
if (!str_contains($layout, 'website.seo')) {
    throw new RuntimeException('Tenant SEO support is missing.');
}
$metadata = json_decode(file_get_contents(__DIR__.'/metadata.json'), true, 512, JSON_THROW_ON_ERROR);
$expectedImage = '/storage/website/2/seo/premium-fitness-birmingham-og-20260922.jpg';
if ($metadata['image'] !== $expectedImage) {
    throw new RuntimeException('Unexpected image path.');
}
$imagePath = $root.'/public'.$expectedImage;
$size = getimagesize($imagePath);
if (!$size || array_slice($size, 0, 3) !== [1200, 630, IMAGETYPE_JPEG]
    || hash_file('sha256', $imagePath) !== hash_file('sha256', __DIR__.'/'.basename($imagePath))) {
    throw new RuntimeException('Public image validation failed.');
}

Illuminate\Support\Facades\DB::transaction(function () use ($metadata, $expectedNode) {
    $gym = App\Models\Gym::where('custom_domain', 'premiumfitness.one')->lockForUpdate()->sole();
    $node = App\Models\ServerNode::findOrFail($gym->server_node_id);
    if ($gym->uuid !== '784089a2-0018-463e-84ab-753226fae0b8' || $gym->id !== 2
        || $node->uuid !== $expectedNode || data_get($gym->settings, 'website.status') !== 'published') {
        throw new RuntimeException('Gym identity or published status did not match.');
    }
    $settings = $gym->settings ?? [];
    $beforeSeo = data_get($settings, 'website.seo');
    $backup = __DIR__.'/seo-before.json';
    $handle = fopen($backup, 'x');
    if (!$handle) {
        throw new RuntimeException('Backup exists; refusing accidental reapplication.');
    }
    chmod($backup, 0600);
    fwrite($handle, json_encode([
        'gym_uuid' => $gym->uuid,
        'domain' => $gym->custom_domain,
        'website_seo' => $beforeSeo,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    fclose($handle);

    $nextSeo = is_array($beforeSeo) ? $beforeSeo : [];
    foreach (['title', 'description', 'keywords'] as $key) {
        data_set($nextSeo, 'pages.home.'.$key, $metadata[$key]);
    }
    $nextSeo['image'] = $metadata['image'];
    $nextSeo['image_alt'] = $metadata['image_alt'];
    data_set($settings, 'website.seo', $nextSeo);
    $gym->settings = $settings;
    $gym->save();

    $actual = $gym->fresh()->settings;
    if (data_get($actual, 'website.seo') != $nextSeo) {
        throw new RuntimeException('Saved SEO did not match.');
    }
    Illuminate\Support\Arr::forget($settings, 'website.seo');
    Illuminate\Support\Arr::forget($actual, 'website.seo');
    if ($actual != $settings) {
        throw new RuntimeException('Unrelated settings changed.');
    }
    echo json_encode([
        'domain' => $gym->custom_domain,
        'seo' => $nextSeo,
        'unrelated_settings_unchanged' => true,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
});
