<?php
/**
 * Debug all email templates to see their HTML structure
 * Run with: php tools/debug_all_templates.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "=== Checking all email templates ===\n\n";

$templates = App\Models\ReachEmailTemplate::all();

foreach ($templates as $template) {
    $html = $template->html ?? '';
    
    echo "=== [{$template->id}] {$template->name} ===\n";
    echo "UUID: {$template->uuid}\n";
    echo "HTML length: " . strlen($html) . "\n";
    
    // Extract the <head> section
    if (preg_match('/<head[^>]*>([\s\S]*?)<\/head>/i', $html, $headMatch)) {
        $head = $headMatch[1];
        echo "HEAD section:\n";
        echo "---START HEAD---\n";
        echo substr($head, 0, 800) . "\n";
        echo "---END HEAD---\n";
    } else {
        echo "NO <head> tag found!\n";
    }
    
    // Check for specific patterns
    $hasStyleTag = preg_match('/<style/i', $html);
    $hasTitleTag = preg_match('/<title/i', $html);
    
    echo "Has <style> tag: " . ($hasStyleTag ? 'YES' : 'NO') . "\n";
    echo "Has <title> tag: " . ($hasTitleTag ? 'YES' : 'NO') . "\n";
    
    // Check order: is title before or after style?
    $stylePos = stripos($html, '<style');
    $titlePos = stripos($html, '<title');
    
    if ($stylePos !== false && $titlePos !== false) {
        if ($titlePos > $stylePos) {
            echo "WARNING: <title> appears AFTER <style> - may be inside style block!\n";
        }
    }
    
    echo "\n";
}
