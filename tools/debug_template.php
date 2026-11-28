<?php
/**
 * Debug script to examine a specific email template's stored HTML
 * Run with: php tools/debug_template.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$uuid = 'be441c39-693d-46f5-b3da-fd8ddd007bb2';
$template = App\Models\ReachEmailTemplate::where('uuid', $uuid)->first();

if (!$template) {
    echo "Template not found with UUID: $uuid\n";
    exit(1);
}

echo "=== TEMPLATE INFO ===\n";
echo "Name: {$template->name}\n";
echo "Subject: {$template->subject}\n";
echo "UUID: {$template->uuid}\n";
echo "HTML length: " . strlen($template->html ?? '') . "\n";
echo "Has editor_state_json: " . ($template->editor_state_json ? 'YES' : 'NO') . "\n";

echo "\n=== FIRST 3000 CHARACTERS OF HTML ===\n";
echo substr($template->html ?? '(empty)', 0, 3000) . "\n";

echo "\n=== LAST 500 CHARACTERS OF HTML ===\n";
echo substr($template->html ?? '(empty)', -500) . "\n";
