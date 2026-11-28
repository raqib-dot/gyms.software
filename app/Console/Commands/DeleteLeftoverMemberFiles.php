<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Member photos, avatars and documents left on disk by earlier purges.
 *
 * Permanently deleting members removed their rows with a query, so their
 * profile photo, avatar and ID, waiver and medical documents stayed on disk
 * with nothing pointing at them. The purge now deletes those files; this
 * finds the ones left by purges before that, lists them, and with --apply
 * deletes them.
 *
 * A file is only a leftover when no row points at it any more and it is
 * older than --min-age-days, so a photo or document being uploaded right now
 * is never touched. Safe to run again.
 *
 * Check-in photos are not covered: their rows were kept, only unlinked from
 * the member, so they cannot be told apart from photos of unknown visitors.
 */
class DeleteLeftoverMemberFiles extends Command
{
    protected $signature = 'members:delete-leftover-files
        {--apply : delete the files (without it, only lists them)}
        {--min-age-days=7 : only files older than this many days}';

    protected $description = 'Delete member photos, avatars and documents that no member points at any more';

    /** Folder, disk and the column that points at files in it. */
    private const FOLDERS = [
        ['disk' => 'local', 'folder' => 'member-photos', 'table' => 'users', 'column' => 'photo_path'],
        ['disk' => 'public', 'folder' => 'avatars', 'table' => 'users', 'column' => 'avatar_path'],
        ['disk' => 'local', 'folder' => 'user-documents', 'table' => 'user_documents', 'column' => 'path'],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $olderThan = now()->subDays(max(1, (int) $this->option('min-age-days')))->getTimestamp();

        $rows = [];
        $failed = 0;

        foreach (self::FOLDERS as $place) {
            if (! Schema::hasTable($place['table']) || ! Schema::hasColumn($place['table'], $place['column'])) {
                continue;
            }

            $disk = Storage::disk($place['disk']);
            if (! $disk->directoryExists($place['folder'])) {
                continue;
            }

            $inUse = [];
            DB::table($place['table'])
                ->whereNotNull($place['column'])
                ->where($place['column'], '!=', '')
                ->orderBy('id')
                ->select(['id', $place['column']])
                ->chunkById(2000, function ($chunk) use (&$inUse, $place) {
                    foreach ($chunk as $row) {
                        $inUse[ltrim((string) $row->{$place['column']}, '/')] = true;
                    }
                });

            $found = 0;
            $deleted = 0;

            foreach ($disk->allFiles($place['folder']) as $path) {
                if (isset($inUse[$path]) || basename($path) === '.gitignore') {
                    continue;
                }

                if ($disk->lastModified($path) >= $olderThan) {
                    continue;
                }

                $found++;
                $this->line($place['disk'].': '.$path, null, 'v');

                if ($apply) {
                    if ($disk->delete($path)) {
                        $deleted++;
                    } else {
                        $failed++;
                    }
                }
            }

            $rows[] = [$place['disk'], $place['folder'], $found, $apply ? $deleted : '-'];
        }

        $this->table(['Disk', 'Folder', 'Files no member points at', 'Deleted'], $rows);

        if (! $apply) {
            $this->line('Nothing was deleted. Run with -v to see each file, then again with --apply to delete them.');
        }

        if ($failed > 0) {
            $this->warn("{$failed} files could not be deleted.");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
