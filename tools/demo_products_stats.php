<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Product;
use App\Models\ProductCategory;

$gymId = 1;

$categoryCount = ProductCategory::withoutGymScope()->where('gym_id', $gymId)->count();
$productCount = Product::withoutGymScope()->where('gym_id', $gymId)->count();

echo "gym_id={$gymId}\n";
echo "categories={$categoryCount}\n";
echo "products={$productCount}\n";

echo "\n[sample_products]\n";
$sample = Product::withoutGymScope()
    ->where('gym_id', $gymId)
    ->where('show_on_pos', true)
    ->where('is_active', true)
    ->orderBy('id')
    ->limit(25)
    ->get(['id', 'sku', 'name', 'slug', 'price', 'track_inventory', 'stock_quantity', 'product_category_id']);

foreach ($sample as $p) {
    echo $p->id
        . "\t" . ($p->sku ?? '')
        . "\t" . $p->name
        . "\t slug=" . $p->slug
        . "\t price=" . $p->price
        . "\t stock=" . ($p->track_inventory ? (string) $p->stock_quantity : 'n/a')
        . "\t cat_id=" . ($p->product_category_id ?? 'NULL')
        . "\n";
}
