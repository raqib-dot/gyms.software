<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class BladeNoInlineEventHandlersTest extends TestCase
{
    /**
     * The CSP allows scripts by nonce only, so the browser silently drops
     * onclick/onsubmit/onerror attributes and the control just stops working.
     * Use a data attribute (see resources/js/inline-actions.js) or bind the
     * listener in the page's @cspNonce script instead.
     */
    public function test_blade_views_have_no_inline_event_handlers(): void
    {
        $views = dirname(__DIR__, 2) . '/resources/views';
        $offenders = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($views)) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/\son[a-z]+\s*=\s*["\']/i', $line)) {
                    $offenders[] = substr($file->getPathname(), strlen($views) + 1) . ':' . ($number + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'Inline event handlers are blocked by the CSP.');
    }
}
