<?php
/**
 * Fix corrupted email templates where <title> tags leaked into <style> blocks.
 * 
 * This script checks all ReachEmailTemplate records and fixes any that have
 * malformed HTML where the <title> tag ended up inside the <style> block.
 * 
 * Run with: php tools/fix_corrupted_templates.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "=== Checking all email templates for corruption ===\n\n";

$templates = App\Models\ReachEmailTemplate::all();
$corrupted = [];
$fixed = [];

foreach ($templates as $template) {
    $html = $template->html ?? '';
    
    // Check for the specific corruption pattern: <style> followed by <title>
    // Pattern: <style> then <title> (with possible whitespace between)
    $hasCorruption = false;
    $issues = [];
    
    // Pattern: <style> tag opens, then <title> appears before style content/closing
    if (preg_match('/<style[^>]*>\s*<title/i', $html)) {
        $hasCorruption = true;
        $issues[] = '<title> tag inside <style> block (style then title)';
    }
    
    // Pattern: <style>\n<title>
    if (preg_match('/<style[^>]*>\s*\n\s*<title/i', $html)) {
        $hasCorruption = true;
        $issues[] = '<title> tag on line after <style> tag';
    }
    
    if ($hasCorruption) {
        $corrupted[] = [
            'id' => $template->id,
            'uuid' => $template->uuid,
            'name' => $template->name,
            'issues' => $issues,
        ];
        
        echo "CORRUPTED: [{$template->id}] {$template->name}\n";
        echo "  UUID: {$template->uuid}\n";
        echo "  Issues: " . implode(', ', $issues) . "\n";
        
        // Show the corrupted section
        if (preg_match('/<style[^>]*>[\s\S]{0,100}/i', $html, $snippet)) {
            echo "  Snippet: " . preg_replace('/\s+/', ' ', $snippet[0]) . "...\n";
        }
        
        // Attempt to fix the corruption
        $fixedHtml = fixCorruptedHtml($html);
        
        if ($fixedHtml !== $html) {
            $template->html = $fixedHtml;
            $template->editor_state_json = null; // Clear editor state to force reload from HTML
            $template->save();
            
            $fixed[] = $template->name;
            echo "  FIXED!\n";
            
            // Show the fixed section
            if (preg_match('/<head[^>]*>[\s\S]{0,300}/i', $fixedHtml, $snippet)) {
                echo "  Fixed HEAD: " . preg_replace('/\s+/', ' ', substr($snippet[0], 0, 200)) . "...\n";
            }
        } else {
            echo "  Could not auto-fix\n";
        }
        
        echo "\n";
    }
}

echo "=== Summary ===\n";
echo "Total templates checked: " . count($templates) . "\n";
echo "Corrupted templates found: " . count($corrupted) . "\n";
echo "Templates fixed: " . count($fixed) . "\n";

if (!empty($fixed)) {
    echo "\nFixed templates:\n";
    foreach ($fixed as $name) {
        echo "  - {$name}\n";
    }
}

/**
 * Fix corrupted HTML where <title> tag leaked into <style> block
 */
function fixCorruptedHtml(string $html): string
{
    // Pattern: <style>\n<title>Email</title>\n  /* CSS */
    // We need to:
    // 1. Extract the <title> from inside the <style>
    // 2. Move it before <style>
    // 3. Close the <style> properly
    
    // Match the corrupted pattern
    if (preg_match('/(<style[^>]*>)\s*(<title[^>]*>.*?<\/title>)\s*([\s\S]*?<\/style>)/i', $html, $matches)) {
        $styleOpen = $matches[1];
        $titleTag = $matches[2];
        $restOfStyle = $matches[3];
        
        // Build the fixed head section:
        // <title>...</title>
        // <style>
        //   CSS content
        // </style>
        $fixedSection = $titleTag . "\n  " . $styleOpen . "\n" . $restOfStyle;
        
        // Replace the corrupted section
        $html = preg_replace(
            '/(<style[^>]*>)\s*(<title[^>]*>.*?<\/title>)\s*([\s\S]*?<\/style>)/i',
            $fixedSection,
            $html
        );
    }
    
    return $html;
}
