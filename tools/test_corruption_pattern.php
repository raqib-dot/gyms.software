<?php
/**
 * Test corruption pattern matching
 */

require_once __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$template = App\Models\ReachEmailTemplate::where('uuid', 'be441c39-693d-46f5-b3da-fd8ddd007bb2')->first();

if (!$template) {
    echo "Template not found\n";
    exit(1);
}

$html = $template->html ?? '';

echo "Template: {$template->name}\n";
echo "HTML length: " . strlen($html) . "\n\n";

// Find <style and <title positions
$stylePos = stripos($html, '<style');
$titlePos = stripos($html, '<title');

echo "Position of <style>: {$stylePos}\n";
echo "Position of <title>: {$titlePos}\n";

if ($titlePos > $stylePos) {
    echo "CORRUPTION: <title> appears AFTER <style> - it's inside the style block!\n";
}

// Extract around the style tag
$around = substr($html, $stylePos, 200);
echo "\nAround <style>:\n";
echo "---\n";
echo $around;
echo "\n---\n";

// Test pattern
$pattern = '/<style[^>]*>\s*\n\s*<title/i';
if (preg_match($pattern, $html)) {
    echo "\nPattern '<style>\\n<title' MATCHED\n";
} else {
    echo "\nPattern '<style>\\n<title' NOT matched\n";
}

// Try simpler pattern
$pattern2 = '/<style>\s*<title/i';
if (preg_match($pattern2, $html)) {
    echo "Pattern '<style>\\s*<title' MATCHED\n";
} else {
    echo "Pattern '<style>\\s*<title' NOT matched\n";
}

// Check exact content after <style>
echo "\n10 chars after '<style>': " . json_encode(substr($html, $stylePos + 7, 10)) . "\n";
