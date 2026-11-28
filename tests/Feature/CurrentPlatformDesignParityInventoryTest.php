<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class CurrentPlatformDesignParityInventoryTest extends TestCase
{
    #[Test]
    public function private_design_reference_inventory_matches_the_current_plan(): void
    {
        $this->assertCount(
            156,
            $this->filesUnder(base_path('resources/design-system')),
            'The private design reference count changed; update specs/003-current-platform-design-parity before continuing.'
        );
    }

    #[Test]
    public function blade_inventory_matches_the_current_plan(): void
    {
        // 333 -> 325: the nine classic kiosk blades were deleted when React became
        // the only kiosk, and kiosk/app.blade.php replaced them.
        // 325 -> 327: admin/kiosk-app/index.blade.php (admin uploads the APKs) and
        // kiosk-app/downloads.blade.php (the gym's Downloads page), added in 28fcebba.
        $this->assertCount(
            327,
            $this->filesUnder(base_path('resources/views'), ['php'], fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.blade.php')),
            'The Blade file count changed; update specs/003-current-platform-design-parity before continuing.'
        );
    }

    #[Test]
    public function javascript_and_typescript_inventory_matches_the_current_plan(): void
    {
        // 844 -> 845: resources/js/kiosk/icons.ts, the kiosk's curated lucide
        // re-export, added so the kiosk boots its own small icon chunk.
        // 845 -> 846: resources/js/kiosk-app-downloads/index.jsx, the React island
        // behind the gym's Downloads -> Kiosk App page, added in 28fcebba.
        $this->assertCount(
            846,
            $this->filesUnder(base_path('resources/js'), ['js', 'jsx', 'ts', 'tsx']),
            'The JS/TS file count changed; update specs/003-current-platform-design-parity before continuing.'
        );
    }

    /**
     * @param array<int, string>|null $extensions
     * @return array<int, string>
     */
    private function filesUnder(string $root, ?array $extensions = null, ?callable $filter = null): array
    {
        if (! is_dir($root)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            if ($extensions !== null && ! in_array(strtolower($file->getExtension()), $extensions, true)) {
                continue;
            }

            if ($filter !== null && ! $filter($file)) {
                continue;
            }

            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }
}
