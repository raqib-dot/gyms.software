<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class CurrentPlatformDesignParityReferenceBoundaryTest extends TestCase
{
    #[Test]
    public function live_production_sources_do_not_import_private_design_system_references(): void
    {
        foreach ($this->liveProductionTextFiles() as $path) {
            $source = file_get_contents($path);

            $this->assertIsString($source);
            $this->assertStringNotContainsString(
                'resources/design-system',
                $source,
                "Private design-system reference leaked in [{$path}]."
            );
            $this->assertStringNotContainsString(
                'design-system/ui_kits',
                $source,
                "Private UI kit reference leaked in [{$path}]."
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function liveProductionTextFiles(): array
    {
        $roots = [
            base_path('resources/views') => ['php'],
            base_path('resources/js') => ['js', 'jsx', 'ts', 'tsx'],
            base_path('resources/css') => ['css'],
            base_path('public') => ['css', 'html', 'js', 'json', 'php', 'svg', 'txt', 'webmanifest', 'xml'],
            base_path('routes') => ['php'],
        ];

        $files = [];

        foreach ($roots as $root => $extensions) {
            if (! is_dir($root)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                    continue;
                }

                if (! in_array(strtolower($file->getExtension()), $extensions, true)) {
                    continue;
                }

                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
