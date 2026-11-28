<?php

namespace App\Console\Commands;

use App\Models\WebcamCapture;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MigrateWebcamCapturesToPrivate extends Command
{
    protected $signature = 'webcam-captures:migrate-to-private {--dry-run : Show what would change without moving files}';

    protected $description = 'Move existing webcam capture files from the public disk to private storage and update webcam_captures.local_path.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $public = Storage::disk('public');
        $private = Storage::disk('local');

        $migrated = 0;
        $skipped = 0;

        WebcamCapture::query()
            ->whereNotNull('local_path')
            ->orderBy('id')
            ->chunk(200, function ($captures) use ($dryRun, $public, $private, &$migrated, &$skipped) {
                foreach ($captures as $capture) {
                    $oldPath = ltrim((string) $capture->local_path, '/');

                    // If it's already on the private disk, skip.
                    if ($private->exists($oldPath)) {
                        $skipped++;
                        continue;
                    }

                    // Only migrate files that currently exist on the public disk.
                    if (!$public->exists($oldPath)) {
                        $skipped++;
                        continue;
                    }

                    $this->line(sprintf('[%s] %s -> private:%s', $dryRun ? 'dry-run' : 'move', $oldPath, $oldPath));

                    if ($dryRun) {
                        $migrated++;
                        continue;
                    }

                    $bytes = $public->get($oldPath);
                    $private->put($oldPath, $bytes);
                    $public->delete($oldPath);

                    $capture->update([
                        'local_path' => $oldPath,
                    ]);

                    $migrated++;
                }
            });

        $this->info("Done. migrated={$migrated} skipped={$skipped}");

        return Command::SUCCESS;
    }
}
