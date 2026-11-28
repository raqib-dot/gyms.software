<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Feedback;
use App\Models\GymClass;
use App\Models\Incident;
use App\Models\LoginAttempt;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Pass;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Terminal;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TurnstileEvent;
use App\Models\User;
use App\Models\UserDocument;
use App\Models\WebAuthnCredential;
use App\Models\WebcamCapture;
use App\Support\MemberFilePaths;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class DatabaseCleanupService
{
    /**
     * Check-in photo reasons that do not prove who was at the terminal. They
     * are kept when the member is purged, see forgetUsersFiles().
     */
    private const FAILED_ATTEMPT_CAPTURE_REASONS = ['failed_pin', 'failed_fingerprint'];

    /**
     * Files of users purged in this run, as disk => [path => true]. They are
     * only removed once the rows are gone for good, so a purge that rolls
     * back never leaves a member without their photo or documents.
     *
     * @var array<string, array<string, true>>
     */
    private array $filesToDelete = [];

    /**
     * Which gym ids exist on this node, looked up once per run.
     *
     * @var array<int, bool>
     */
    private array $gymsOnThisNode = [];

    /**
     * Permanently delete soft-deleted rows older than $retentionDays, scoped to a gym.
     *
     * Returns counts keyed by entity.
     */
    public function cleanupGym(int $gymId, int $retentionDays = 30): array
    {
        $retentionDays = max(1, min(3650, $retentionDays));
        $cutoff = now()->subDays($retentionDays);
        $this->filesToDelete = [];
        $this->gymsOnThisNode = [];

        $counts = DB::transaction(function () use ($gymId, $cutoff) {
            $counts = [];

            // -----------------------------
            // Core: purge soft-deleted rows (leave non-deleted history intact)
            // -----------------------------
            $counts['transactions'] = $this->forceDeleteChunked(
                queryFactory: fn () => Transaction::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['transaction_items'] = 0; // cascadeOnDelete from transactions

            $counts['payments'] = $this->forceDeleteChunked(
                queryFactory: fn () => Payment::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['memberships'] = $this->forceDeleteChunked(
                queryFactory: fn () => Membership::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['users'] = $this->forceDeleteUsersChunked(
                fn () => User::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            // -----------------------------
            // Catalog & schedule data
            // -----------------------------
            $counts['products'] = $this->forceDeleteChunked(
                queryFactory: fn () => Product::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['product_categories'] = $this->forceDeleteChunked(
                queryFactory: fn () => ProductCategory::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['membership_plans'] = $this->forceDeleteChunked(
                // memberships.membership_plan_id cascades on delete, so force-deleting a plan
                // would also hard-delete every membership still on it: paused, pending and
                // resumed members, plus soft-deleted ones still inside the retention window.
                // pending_plan_id and previous_plan_id null out instead, which would silently
                // drop a booked plan change (the member stays on, and is billed for, the old
                // plan) and wipe the plan history. Only purge plans no membership points at
                // in any of the three columns; the rest stay soft-deleted until those
                // memberships are gone. Raw table, so no tenant or soft-delete scope applies.
                queryFactory: fn () => MembershipPlan::onlyTrashed()
                    ->where('gym_id', $gymId)
                    ->where('deleted_at', '<', $cutoff)
                    ->whereNotExists(function ($query) {
                        $query->selectRaw('1')
                            ->from('memberships')
                            ->where(function ($references) {
                                $references->whereColumn('memberships.membership_plan_id', 'membership_plans.id')
                                    ->orWhereColumn('memberships.pending_plan_id', 'membership_plans.id')
                                    ->orWhereColumn('memberships.previous_plan_id', 'membership_plans.id');
                            });
                    })
            );

            // Bookings and sessions go before class types, so a class type
            // whose last deleted sessions go in this run can go with them.
            $counts['class_bookings'] = $this->forceDeleteChunked(
                queryFactory: fn () => ClassBooking::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['class_schedules'] = $this->forceDeleteChunked(
                queryFactory: fn () => ClassSchedule::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['classes'] = $this->forceDeleteChunked(
                // class_schedules.gym_class_id cascades on delete, and class_bookings
                // cascade from their session. Deleting a class type only removes its
                // upcoming sessions, so purging the type would also hard-delete every
                // past session of it that was never deleted, with the attendance and
                // paid drop-in bookings on them. Only purge a class type no session
                // points at, deleted or not; the rest stay soft-deleted and keep the
                // history readable. Raw table, so no tenant or soft-delete scope applies.
                queryFactory: fn () => GymClass::onlyTrashed()
                    ->where('gym_id', $gymId)
                    ->where('deleted_at', '<', $cutoff)
                    ->whereNotExists(function ($query) {
                        $query->selectRaw('1')
                            ->from('class_schedules')
                            ->whereColumn('class_schedules.gym_class_id', 'gym_classes.id');
                    })
            );

            // -----------------------------
            // Misc
            // -----------------------------
            $counts['passes'] = $this->forceDeleteChunked(
                queryFactory: fn () => Pass::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['terminals'] = $this->forceDeleteChunked(
                queryFactory: fn () => Terminal::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['feedback'] = $this->forceDeleteChunked(
                queryFactory: fn () => Feedback::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['incidents'] = $this->forceDeleteChunked(
                queryFactory: fn () => Incident::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            $counts['turnstile_events'] = $this->forceDeleteChunked(
                queryFactory: fn () => TurnstileEvent::onlyTrashed()->where('gym_id', $gymId)->where('deleted_at', '<', $cutoff)
            );

            // Filter out zeroes to keep the UI message clean.
            return array_filter($counts, fn (int $count) => $count > 0);
        });

        $this->deleteCollectedFiles();

        return $counts;
    }

    /**
     * Permanently delete the soft-deleted users $queryFactory picks, with
     * their files and the copies of their details. Used by Software Admin's
     * "purge soft-deleted users" and by Admin Settings' PURGE.
     *
     * @param  callable():\Illuminate\Database\Eloquent\Builder  $queryFactory
     */
    public function purgeUsers(callable $queryFactory): int
    {
        $this->filesToDelete = [];
        $this->gymsOnThisNode = [];

        $deleted = DB::transaction(fn () => $this->forceDeleteUsersChunked($queryFactory));

        $this->deleteCollectedFiles();

        return $deleted;
    }

    /**
     * @param  callable():\Illuminate\Database\Eloquent\Builder  $queryFactory
     */
    private function forceDeleteUsersChunked(callable $queryFactory): int
    {
        return $this->forceDeleteChunked(
            queryFactory: $queryFactory,
            beforeForceDeleteIds: function (array $ids) {
                // Remove security/user-only artifacts; other history should null-out via FK constraints.
                WebAuthnCredential::whereIn('user_id', $ids)->delete();
                // $ids are already this gym's users. Drop the tenant scope so rows they
                // left at a linked gym are cleared too, not just the current gym's.
                LoginAttempt::withoutGlobalScope('gym')->whereIn('user_id', $ids)->delete();

                // audit_logs.user_id is the person who did the action, not the person it
                // was done to, so these rows are the gym's record of refunds, edits and
                // deletions that person made to other members. Keep them and only drop
                // the link to the purged account, as the central FK's nullOnDelete does.
                // Done by hand because the per-gym schema has no FK on this column.
                // toBase() so the audit row's updated_at is not rewritten.
                AuditLog::withoutGlobalScope('gym')->whereIn('user_id', $ids)->toBase()->update(['user_id' => null]);

                // Rows about the purged person keep what happened and when, but
                // not the copies of their details (address, date of birth,
                // medical notes) that would otherwise outlive their record.
                AuditLog::forgetValuesFor(User::class, $ids);

                $this->forgetUsersFiles($ids);
            }
        );
    }

    /**
     * Collect the files a purged user leaves behind and remove the rows that
     * point at them.
     *
     * The user row is removed by a query, so no model events run. Their
     * profile photo was never deleted. Their ID, waiver and medical documents
     * lost their rows through the FK cascade but stayed on disk with nothing
     * pointing at them, so not even the gym purge could find them later. And
     * every check-in photo of them stayed, only unlinked from the member.
     *
     * A file is only collected when it sits where the app writes that kind
     * of file, and for photos, in the member's own gym folder. photo_path is
     * free text from the CSV import, and the same disk holds every other
     * gym's logos and exports at paths anyone can guess, so a member pointed
     * at one of those must never take it with them.
     *
     * Photos from a failed PIN or fingerprint attempt are kept, only
     * unlinked from the member. A failed attempt does not prove who was at
     * the terminal: the photo may show someone else trying the member's PIN,
     * and it is the gym's evidence of that.
     *
     * @param  array<int, int>  $ids
     */
    private function forgetUsersFiles(array $ids): void
    {
        DB::table('users')
            ->whereIn('id', $ids)
            ->get(['id', 'gym_id', 'photo_path', 'avatar_path'])
            ->each(function ($user) {
                // Every member photo is written to the private local disk.
                $this->queueFile('local', MemberFilePaths::memberPhoto($user->photo_path, $user->gym_id));
                // Avatars are uploaded to the public disk.
                $this->queueFile('public', MemberFilePaths::avatar($user->avatar_path));
            });

        if (Schema::hasTable('user_documents')) {
            UserDocument::query()
                ->whereIn('user_id', $ids)
                ->select(['id', 'path'])
                ->chunkById(500, function ($documents) {
                    foreach ($documents as $document) {
                        // Documents are always stored on the private local disk.
                        $this->queueFile('local', MemberFilePaths::userDocument($document->path));
                    }

                    UserDocument::query()->whereKey($documents->modelKeys())->delete();
                });
        }

        $capturesOfPurged = fn () => WebcamCapture::query()
            ->withoutGlobalScope('gym')
            ->whereIn('user_id', $ids);

        // Kept as evidence, see above. Unlinked by hand because the per-gym
        // schema has no FK to do it. toBase() so updated_at is not rewritten.
        $capturesOfPurged()
            ->whereIn('reason', self::FAILED_ATTEMPT_CAPTURE_REASONS)
            ->toBase()
            ->update(['user_id' => null]);

        $capturesOfPurged()
            ->select(['id', 'gym_id', 'local_path', 's3_key'])
            ->chunkById(500, function ($captures) {
                foreach ($captures as $capture) {
                    if (trim((string) $capture->local_path) !== '') {
                        $this->queueFile('local', $this->checkInCapturePath($capture->local_path, $capture->gym_id));
                    } else {
                        // Older captures were kept on S3 only.
                        $this->queueFile('s3', $this->checkInCapturePath($capture->s3_key, $capture->gym_id));
                    }
                }

                WebcamCapture::query()->withoutGlobalScope('gym')->whereKey($captures->modelKeys())->delete();
            });
    }

    /**
     * A check-in photo of a purged member that may be deleted, or null.
     *
     * Normally only a photo in the capture's own gym folder. A gym that moved
     * node keeps the paths from the old node, where it had another id, and the
     * move writes the photos there, so they sit in the folder of that old id.
     * Skipping them left photos of deleted members' faces on disk with nothing
     * pointing at them. When no gym on this node has that id, no other gym can
     * own the folder, so the photo goes with the member. When another gym here
     * has that id, the folder may be its own, so the photo is kept.
     */
    private function checkInCapturePath(?string $path, int|string|null $gymId): ?string
    {
        $own = MemberFilePaths::checkInCapture($path, $gymId);
        if ($own !== null) {
            return $own;
        }

        $path = ltrim(trim((string) $path), '/');
        if (preg_match('#^(?:gyms/(\d+)/check-in-captures/|webcam-captures/(\d+)/)#', $path, $matches) !== 1) {
            return null;
        }

        $folderGymId = (int) (($matches[1] ?? '') !== '' ? $matches[1] : ($matches[2] ?? 0));
        if ($folderGymId <= 0 || $folderGymId === (int) $gymId || $this->gymIsOnThisNode($folderGymId)) {
            return null;
        }

        return MemberFilePaths::checkInCapture($path, $folderGymId);
    }

    private function gymIsOnThisNode(int $gymId): bool
    {
        if (! array_key_exists($gymId, $this->gymsOnThisNode)) {
            try {
                // Raw table, so a soft-deleted gym still counts as here.
                $this->gymsOnThisNode[$gymId] = DB::table('gyms')->where('id', $gymId)->exists();
            } catch (\Throwable) {
                // When we cannot tell, keep the photo.
                $this->gymsOnThisNode[$gymId] = true;
            }
        }

        return $this->gymsOnThisNode[$gymId];
    }

    /**
     * @param  string|null  $path  a path MemberFilePaths accepted, or null to skip
     */
    private function queueFile(string $disk, ?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->filesToDelete[$disk][$path] = true;
    }

    /**
     * Delete the files collected during the purge, once the rows are gone.
     *
     * A file another row still points at is kept: a CSV import can give
     * several members the same photo path. A file that cannot be deleted is
     * logged and skipped, since the rows are already gone.
     */
    private function deleteCollectedFiles(): void
    {
        $files = $this->filesToDelete;
        $this->filesToDelete = [];

        foreach ($files as $disk => $paths) {
            // Old S3-only captures on a node with no S3 set up.
            if (! is_array(config("filesystems.disks.{$disk}"))) {
                Log::warning('Purged member files are on a disk this node has no settings for', [
                    'disk' => $disk,
                    'files' => count($paths),
                ]);

                continue;
            }

            foreach (array_chunk(array_keys($paths), 500) as $chunk) {
                $keep = $this->pathsStillInUse($chunk);

                foreach ($chunk as $path) {
                    if (isset($keep[$path])) {
                        continue;
                    }

                    try {
                        Storage::disk($disk)->delete($path);
                    } catch (\Throwable $e) {
                        Log::warning('Could not delete a purged member\'s file', [
                            'disk' => $disk,
                            'path' => $path,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<string, true>
     */
    private function pathsStillInUse(array $paths): array
    {
        $inUse = [];

        $mark = function ($found) use (&$inUse) {
            foreach ($found as $path) {
                $inUse[ltrim((string) $path, '/')] = true;
            }
        };

        // Some rows store the same path with a leading slash.
        $variants = array_merge($paths, array_map(fn (string $path): string => '/'.$path, $paths));

        try {
            $mark(DB::table('users')->whereIn('photo_path', $variants)->pluck('photo_path'));
            $mark(DB::table('users')->whereIn('avatar_path', $variants)->pluck('avatar_path'));

            if (Schema::hasTable('user_documents')) {
                $mark(UserDocument::query()->whereIn('path', $variants)->pluck('path'));
            }

            $mark(WebcamCapture::query()->withoutGlobalScope('gym')->whereIn('local_path', $variants)->pluck('local_path'));
            $mark(WebcamCapture::query()->withoutGlobalScope('gym')->whereIn('s3_key', $variants)->pluck('s3_key'));
        } catch (\Throwable $e) {
            // When we cannot tell whether a file is still used, keep it.
            Log::warning('Could not check which purged member files are still in use', ['error' => $e->getMessage()]);

            return array_fill_keys($paths, true);
        }

        return $inUse;
    }

    /**
     * Chunk through IDs and force-delete rows.
     *
     * @param  callable():\Illuminate\Database\Eloquent\Builder  $queryFactory
     * @param  null|callable(array<int>):void  $beforeForceDeleteIds
     */
    private function forceDeleteChunked(callable $queryFactory, ?callable $beforeForceDeleteIds = null): int
    {
        $deleted = 0;

        $queryFactory()->select('id')->orderBy('id')->chunkById(500, function ($rows) use (&$deleted, $beforeForceDeleteIds, $queryFactory) {
            $ids = $rows->pluck('id')->all();
            if (!$ids) {
                return;
            }

            if ($beforeForceDeleteIds) {
                $beforeForceDeleteIds($ids);
            }

            // Ensure we only force-delete the same selection.
            $deleted += $queryFactory()->whereIn('id', $ids)->forceDelete();
        });

        return $deleted;
    }
}
