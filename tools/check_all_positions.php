<?php
/**
 * Check style/title positions in all templates
 */

require_once __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$templates = App\Models\ReachEmailTemplate::all();

echo "=== Checking all templates for style/title order ===\n\n";

$corrupted = [];

foreach ($templates as $template) {
    $html = $template->html ?? '';
    
    $stylePos = stripos($html, '<style');
    $titlePos = stripos($html, '<title');
    
    echo "[{$template->id}] {$template->name}\n";
    echo "  Style pos: {$stylePos}, Title pos: {$titlePos}\n";
    
    if ($stylePos !== false && $titlePos !== false && $titlePos > $stylePos) {
        echo "  *** CORRUPTED: <title> appears AFTER <style> ***\n";
        
        // Show the around style section
        $around = substr($html, $stylePos, 100);
        echo "  Around style: " . json_encode($around) . "\n";
        
        $corrupted[] = $template;
    }
    echo "\n";
}

echo "=== Summary ===\n";
echo "Total corrupted: " . count($corrupted) . "\n";

if (!empty($corrupted)) {
    echo "\nFixing corrupted templates...\n";
    
    foreach ($corrupted as $template) {
        $html = $template->html ?? '';
        $fixed = fixHtml($html);
        
        if ($fixed !== $html) {
            $template->html = $fixed;
            $template->editor_state_json = null;
            $template->save();
            echo "  Fixed: {$template->name}\n";
        }
    }
}

function fixHtml(string $html): string
{
    // Extract <title> from inside <style> and move it before
    // Pattern: <style>...<title>...</title>...CSS...</style>
    
    // First, find if title is inside style
    $styleStart = stripos($html, '<style');
    $styleEnd = stripos($html, '</style>');
    $titleStart = stripos($html, '<title');
    $titleEnd = stripos($html, '</title>');
    
    if ($styleStart === false || $titleStart === false) {
        return $html;
    }
    
    // Is title inside the style tag?
    if ($titleStart > $styleStart && $titleEnd < $styleEnd) {
        // Extract the title tag
        $titleTag = substr($html, $titleStart, $titleEnd - $titleStart + 8); // +8 for </title>
        
        // Remove title from inside style
        $html = substr($html, 0, $titleStart) . substr($html, $titleEnd + 8);
        
        // Find the position to insert title (after viewport meta, before style)
        $viewportPos = stripos($html, 'viewport');
        if ($viewportPos !== false) {
            $gtAfterViewport = strpos($html, '>', $viewportPos);
            if ($gtAfterViewport !== false) {
                $insertPos = $gtAfterViewport + 1;
                $html = substr($html, 0, $insertPos) . "\n  " . $titleTag . substr($html, $insertPos);
            }
        }
    }
    
    return $html;
}
