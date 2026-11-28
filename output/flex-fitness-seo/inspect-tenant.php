<?php
require '/home/manflexfitness/webapps/gym-node-man-flexfitness/vendor/autoload.php';
$app = require '/home/manflexfitness/webapps/gym-node-man-flexfitness/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$gym = App\Models\Gym::where('custom_domain', 'flexfitnessgym.uk')->sole();
echo json_encode([
    'id' => $gym->id,
    'uuid' => $gym->uuid,
    'name' => $gym->name,
    'slug' => $gym->slug,
    'custom_domain' => $gym->custom_domain,
    'server_node_id' => $gym->server_node_id,
    'node_role' => config('cluster.node_role'),
    'website_status' => data_get($gym->settings, 'website.status'),
    'template_key' => data_get($gym->settings, 'website.template_key'),
    'seo' => data_get($gym->settings, 'website.seo'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
