<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Support\Billing\MembershipPlanCurrencySync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Twilio\Exceptions\RestException;

class GymDataPurgeService
{
    private const SKIP_FILE_PATHS = [
        MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN,
    ];

    /**
     * How many kept paths go back in the reply after a move. Every check-in is
     * photographed, so a busy gym can have tens of thousands of files, and a reply that
     * size can time out after the purge has committed. The admin would then record a
     * failed clean-up for a purge that worked. The full list is in the file this node
     * writes first (source_list_file), so the reply only needs counts and a sample.
     */
    public const REPLY_KEPT_PATHS_LIMIT = 500;

    /**
     * Tables with a gym_id whose rows are the platform's own records, not the gym's data:
     * the launch record of a gym's own server (the only place its Vultr instance, NodePanel
     * ids and DNS state are written down, so the server cannot be torn down without it) and
     * hardware orders (the platform's sales, each with the gym's name copied onto it).
     * Their foreign keys set gym_id to null when the gym goes. A sweep by gym_id on the
     * admin node must do the same, not delete them.
     */
    public const PLATFORM_OWNED_TABLES = ['server_node_launches', 'shop_orders'];

    /** Member subscription states that can never collect again. */
    private const STOPPED_MEMBER_SUBSCRIPTION_STATUSES = ['cancelled', 'canceled', 'finished', 'expired', 'incomplete_expired'];

    /**
     * How many members of the gym still have a GoCardless or Stripe subscription
     * that looks live here. Same rule as MemberDeletionService uses before it lets
     * a member be deleted.
     */
    public function liveMemberSubscriptionCount(int $gymId): int
    {
        if (! MemberBillingProfile::storageReady(false)) {
            return 0;
        }

        return (int) MemberBillingProfile::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->whereIn('provider', ['gocardless', 'stripe'])
            ->whereNotNull('provider_subscription_id')
            ->where('provider_subscription_id', '!=', '')
            ->where(fn ($query) => $query->whereNull('subscription_status')
                ->orWhereNotIn('subscription_status', self::STOPPED_MEMBER_SUBSCRIPTION_STATUSES))
            ->distinct()
            ->count('user_id');
    }

    /**
     * Hand the gym's bought SMS number back to Twilio. Returns what to tell the admin
     * when Twilio did not release it, or null when no number is left rented.
     */
    private function releaseSmsNumber(int $gymId): ?string
    {
        if (! Schema::hasTable('gym_sms_addons')) {
            return null;
        }

        $addons = DB::table('gym_sms_addons')
            ->where('gym_id', $gymId)
            ->get(['twilio_phone_number', 'twilio_phone_number_sid']);

        foreach ($addons as $addon) {
            $sid = trim((string) $addon->twilio_phone_number_sid);
            if ($sid === '') {
                continue;
            }

            // Never take a number away from another gym whose row names the same SID.
            if (DB::table('gym_sms_addons')->where('twilio_phone_number_sid', $sid)->where('gym_id', '!=', $gymId)->exists()) {
                continue;
            }

            try {
                app(TwilioService::class)->releaseNumber($sid);
            } catch (\Throwable $e) {
                // Twilio no longer has the number, so there is nothing left to release.
                if ($e instanceof RestException && $e->getStatusCode() === 404) {
                    continue;
                }

                Log::error('Could not release the SMS number of a gym being deleted', [
                    'gym_id' => $gymId,
                    'twilio_phone_number' => $addon->twilio_phone_number,
                    'twilio_phone_number_sid' => $sid,
                    'error' => $e->getMessage(),
                ]);

                $number = trim((string) $addon->twilio_phone_number);

                return "Twilio did not release the gym's SMS number ".($number !== '' ? "{$number} ({$sid})" : $sid).': '
                    .rtrim(trim($e->getMessage()), '.').'. Try again, or release the number in the Twilio console first.';
            }

            Log::info('Released the SMS number of a gym being deleted', [
                'gym_id' => $gymId,
                'twilio_phone_number' => $addon->twilio_phone_number,
                'twilio_phone_number_sid' => $sid,
            ]);
        }

        return null;
    }

    public static function membersStillPayingMessage(int $count): string
    {
        $who = $count === 1 ? '1 member still pays' : "{$count} members still pay";

        return "{$who} this gym by Direct Debit or card. Deleting the gym would leave those payments running with no record of them. Cancel their memberships first, then delete the gym.";
    }

    /**
     * Purge a gym's single-db data and related file artifacts from the current node.
     *
     * $afterMigration: this is the old node's copy of a gym that has just moved to another
     * node. Its rows go, but every file stays on this disk. The move copies all rows but only
     * some files (member photos, check-in pictures and, only when there are photos, the
     * logos), and a failed photo copy does not stop the move. The new node's rows still point
     * at the rest (member documents, email attachments, class pictures), and this node cannot
     * tell which copies arrived, so deleting here could destroy the only copy. The kept
     * files are listed in file_cleanup.kept_paths so the move can record where they are.
     * A long list is cut to REPLY_KEPT_PATHS_LIMIT there (kept_paths_truncated, with
     * by_source counts); the full list is in file_cleanup.source_list_file.
     *
     * @return array{
     *   success: bool,
     *   message?: string,
     *   purged_gym_id?: int,
     *   purged_users?: int,
     *   purged_tables?: array<string,int>,
     *   file_cleanup?: array<string,mixed>
     * }
     */
    public function purgeSingleDbGym(Gym $gym, bool $afterMigration = false): array
    {
        $gym->loadMissing('gymNetwork');

        if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
            return [
                'success' => false,
                'message' => 'Refusing to purge: this gym is in a linked-gym network with share_dataset=true. Purging would orphan shared data; split/disable shared dataset first.',
            ];
        }

        // Deleting a gym whose members still pay by Direct Debit or card: GoCardless
        // and Stripe keep collecting after the rows are gone, and nothing would then
        // record the money or let anyone stop it. Only the node that hosts the gym
        // holds its billing records, so the admin node leaves this check to that node
        // for a gym hosted elsewhere. A move keeps the subscriptions on the new node.
        if (! $afterMigration && ! MembershipPlanCurrencySync::gymIsHostedOnAnotherNode($gym)) {
            $paying = $this->liveMemberSubscriptionCount((int) $gym->id);
            if ($paying > 0) {
                return [
                    'success' => false,
                    'message' => self::membersStillPayingMessage($paying),
                    'members_still_paying' => $paying,
                ];
            }
        }

        $gymId = (int) $gym->id;

        // Collect the file paths while the rows that name them still exist, but delete the
        // files only after the rows are gone for good. If the database purge fails and rolls
        // back, the gym keeps working with all its files. The worst case the other way round
        // is a file left on disk with no row, never a row pointing at a deleted file.
        // After a move the paths are still collected: the files stay, and once the rows are
        // gone the list returned here is the only record of which files belonged to the gym.
        $fileReferences = $this->collectGymFileReferences($gymId);

        // Also keep the list on this node's disk, written before anything is deleted. The
        // reply that carries it can be lost (a timeout, or a very long list), and a retry
        // then finds the gym gone and has nothing to list.
        $keptReport = $afterMigration ? $this->keptFilesReport($fileReferences) : null;
        $sourceListFile = $keptReport !== null ? $this->writeKeptFilesList($gym, $keptReport['kept_paths']) : null;

        $gymScopedTables = $this->listTablesWithGymIdColumn();
        $keepPlatformRecords = (string) config('cluster.node_role', 'admin') === 'admin';
        $purgedTables = [];

        // A bought SMS number is rented from Twilio by the month, and the row deleted below
        // is the only place its SID is kept. Hand it back while the SID is still known, and
        // stop if Twilio refuses, so the number is never left rented with no record of it.
        // Not after a move: the gym keeps using the number on its new node.
        if (! $afterMigration) {
            $releaseFailure = $this->releaseSmsNumber($gymId);
            if ($releaseFailure !== null) {
                return [
                    'success' => false,
                    'message' => $releaseFailure,
                ];
            }
        }

        DB::beginTransaction();
        try {
            // Child tables without gym_id.
            if (Schema::hasTable('transactions') && Schema::hasTable('transaction_items')) {
                $txIds = DB::table('transactions')->where('gym_id', $gymId)->pluck('id');
                if ($txIds->isNotEmpty()) {
                    $deleted = 0;
                    foreach ($txIds->chunk(1000) as $chunk) {
                        $deleted += DB::table('transaction_items')->whereIn('transaction_id', $chunk->all())->delete();
                    }
                    if ($deleted > 0) {
                        $purgedTables['transaction_items'] = $deleted;
                    }
                }
            }

            if (Schema::hasTable('feedback') && Schema::hasTable('feedback_internal_notes')) {
                $feedbackIds = DB::table('feedback')->where('gym_id', $gymId)->pluck('id');
                if ($feedbackIds->isNotEmpty()) {
                    $deleted = 0;
                    foreach ($feedbackIds->chunk(1000) as $chunk) {
                        $deleted += DB::table('feedback_internal_notes')->whereIn('feedback_id', $chunk->all())->delete();
                    }
                    if ($deleted > 0) {
                        $purgedTables['feedback_internal_notes'] = $deleted;
                    }
                }
            }

            foreach ($gymScopedTables as $table) {
                if (in_array($table, ['gyms', 'users'], true)) {
                    continue;
                }

                // The admin node keeps the platform's own records and only unlinks them
                // from the gym. A client node holds at most copies that a move brought
                // over, and those go with the gym.
                if ($keepPlatformRecords && in_array($table, self::PLATFORM_OWNED_TABLES, true)) {
                    DB::table($table)->where('gym_id', $gymId)->update(['gym_id' => null]);

                    continue;
                }

                $deleted = DB::table($table)->where('gym_id', $gymId)->delete();
                if ($deleted > 0) {
                    $purgedTables[$table] = $deleted;
                }
            }

            $purgedUsers = DB::table('users')->where('gym_id', $gymId)->delete();
            if ($purgedUsers > 0) {
                $purgedTables['users'] = $purgedUsers;
            }

            $deletedGyms = DB::table('gyms')->where('id', $gymId)->delete();
            if ($deletedGyms > 0) {
                $purgedTables['gyms'] = $deletedGyms;
            }

            $residual = [];
            foreach ($gymScopedTables as $table) {
                if (!Schema::hasTable($table)) {
                    continue;
                }

                $count = DB::table($table)->where('gym_id', $gymId)->count();
                if ($count > 0) {
                    $residual[$table] = $count;
                }
            }

            if ($residual !== []) {
                throw new \RuntimeException('Residual gym rows remained after purge: ' . json_encode($residual));
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return [
                'success' => false,
                'message' => 'Database purge failed: ' . $e->getMessage(),
            ];
        }

        // The gym is gone at this point, so a file that will not delete is reported and
        // logged, not treated as a failed purge. Failing here would tell the caller the gym
        // still exists when it does not.
        if ($keptReport !== null) {
            $fileCleanup = $keptReport;
            $fileCleanup['source_list_file'] = $sourceListFile;

            $bySource = [];
            foreach ($keptReport['kept_paths'] as $file) {
                foreach ($file['sources'] as $source) {
                    $bySource[$source] = ($bySource[$source] ?? 0) + 1;
                }
            }
            $fileCleanup['by_source'] = $bySource;

            // Cut the list only when this node saved the full one. Without that file the
            // reply is the only record, so it carries every path.
            if ($sourceListFile !== null && count($keptReport['kept_paths']) > self::REPLY_KEPT_PATHS_LIMIT) {
                $fileCleanup['kept_paths'] = array_slice($keptReport['kept_paths'], 0, self::REPLY_KEPT_PATHS_LIMIT);
                $fileCleanup['kept_paths_truncated'] = true;
            }
            Log::info('Gym purge after a move kept its files on this node', [
                'gym_id' => $gymId,
                'kept_file_count' => $fileCleanup['total_paths'],
                'list_file' => $sourceListFile,
            ]);
        } else {
            $fileCleanup = $this->purgeFileReferences($fileReferences);
            $fileCleanup['files_kept_after_migration'] = false;
        }
        if (!($fileCleanup['success'] ?? false)) {
            Log::warning('Gym purge left files it could not delete', [
                'gym_id' => $gymId,
                'failed_paths' => $fileCleanup['failed_paths'] ?? [],
            ]);
        }

        return [
            'success' => true,
            'purged_gym_id' => $gymId,
            'purged_users' => $purgedUsers,
            'purged_tables' => $purgedTables,
            'file_cleanup' => $fileCleanup,
        ];
    }

    /**
     * The files the gym's rows point at on this node, for a purge that keeps them (the old
     * node's copy after a move). Call it before the rows are deleted: afterwards nothing
     * says which files were the gym's, and member photos and ID proofs would sit on a node
     * that no longer serves the gym with no trail pointing at them.
     *
     * @return array{success: true, total_paths: int, deleted_paths: 0, files_kept_after_migration: true, kept_paths: array<int,array{path:string,sources:array<int,string>,disks:array<int,string>}>}
     */
    public function gymFilesKeptReport(Gym $gym): array
    {
        return $this->keptFilesReport($this->collectGymFileReferences((int) $gym->id));
    }

    /**
     * Where this node keeps the list of files a moved gym left behind, relative to the
     * local disk (storage/app/private).
     */
    public static function keptFilesListPath(string $gymUuid): string
    {
        return 'purged-gyms/' . preg_replace('/[^A-Za-z0-9-]/', '', $gymUuid) . '-files-kept.json';
    }

    /**
     * Write the kept-files list to this node's local disk. Returns its path, or null when it
     * could not be written (the full list then goes back in the reply).
     *
     * @param array<int,array{path:string,sources:array<int,string>,disks:array<int,string>}> $keptPaths
     */
    private function writeKeptFilesList(Gym $gym, array $keptPaths): ?string
    {
        $uuid = (string) $gym->uuid;
        if ($uuid === '') {
            return null;
        }

        $path = self::keptFilesListPath($uuid);
        try {
            $written = Storage::disk('local')->put($path, (string) json_encode([
                'gym_id' => (int) $gym->id,
                'gym_uuid' => $uuid,
                'gym_name' => (string) $gym->name,
                'recorded_at' => now()->toIso8601String(),
                'files' => $keptPaths,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $written ? $path : null;
        } catch (\Throwable $e) {
            Log::warning('Could not write the list of files a moved gym left on this node', [
                'gym_id' => (int) $gym->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param array<int,array{path:string,from_s3_key:bool,sources:array<int,string>,disks?:array<int,string>}> $fileReferences
     * @return array{success: true, total_paths: int, deleted_paths: 0, files_kept_after_migration: true, kept_paths: array<int,array{path:string,sources:array<int,string>,disks:array<int,string>}>}
     */
    private function keptFilesReport(array $fileReferences): array
    {
        $kept = [];
        foreach ($fileReferences as $ref) {
            $kept[] = [
                'path' => (string) $ref['path'],
                'sources' => array_values(array_unique($ref['sources'] ?? [])),
                'disks' => $this->resolveCandidateDisks(
                    (bool) ($ref['from_s3_key'] ?? false),
                    is_array($ref['disks'] ?? null) ? $ref['disks'] : []
                ),
            ];
        }

        return [
            'success' => true,
            'total_paths' => count($kept),
            'deleted_paths' => 0,
            'files_kept_after_migration' => true,
            'kept_paths' => $kept,
        ];
    }

    /**
     * @return array<int,string>
     */
    private function listAllTables(): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            $dbName = (string) DB::connection()->getDatabaseName();
            return collect(DB::select(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_type = ?',
                [$dbName, 'BASE TABLE']
            ))->map(fn ($row) => (string) ($row->table_name ?? $row->TABLE_NAME ?? ''))
                ->filter(fn (string $table): bool => $table !== '')
                ->values()
                ->all();
        }

        if ($driver === 'sqlite') {
            return collect(DB::select("SELECT name AS table_name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"))
                ->map(fn ($row) => (string) ($row->table_name ?? ''))
                ->filter(fn (string $table): bool => $table !== '')
                ->values()
                ->all();
        }

        return [];
    }

    /**
     * @return array<int,string>
     */
    private function listTablesWithGymIdColumn(): array
    {
        return collect($this->listAllTables())
            ->filter(fn (string $table): bool => Schema::hasTable($table) && Schema::hasColumn($table, 'gym_id'))
            ->values()
            ->all();
    }

    /**
     * @return array<int,array{path:string,from_s3_key:bool,sources:array<int,string>,disks?:array<int,string>}>
     */
    private function collectGymFileReferences(int $gymId): array
    {
        $refs = [];
        $gymScopedTables = array_fill_keys($this->listTablesWithGymIdColumn(), true);

        foreach ($this->listAllTables() as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $columns = Schema::getColumnListing($table);
            $fileColumns = array_values(array_filter($columns, fn (string $column): bool => $column === 's3_key' || str_ends_with($column, '_path')));
            if ($fileColumns === []) {
                continue;
            }

            foreach ($fileColumns as $column) {
                $query = DB::table($table)->whereNotNull($column)->where($column, '!=', '');

                if ($table === 'gyms') {
                    $query->where('id', $gymId);
                } elseif (isset($gymScopedTables[$table])) {
                    $query->where('gym_id', $gymId);
                } else {
                    continue;
                }

                $values = $query->pluck($column)->all();
                foreach ($values as $value) {
                    if (!is_string($value)) {
                        continue;
                    }

                    $path = ltrim(trim($value), '/');
                    if ($path === '' || in_array($path, self::SKIP_FILE_PATHS, true)) {
                        continue;
                    }

                    if (!isset($refs[$path])) {
                        $refs[$path] = [
                            'path' => $path,
                            'from_s3_key' => false,
                            'sources' => [],
                        ];
                    }

                    if ($column === 's3_key') {
                        $refs[$path]['from_s3_key'] = true;
                    }

                    // Profile pictures are stored on the public disk, open
                    // to anyone with the link. Looking only on the private
                    // disk left every member's face online after the purge.
                    if ($table === 'users' && $column === 'avatar_path') {
                        $refs[$path]['disks'][] = 'public';
                    }

                    // Class pictures are on the public disk too (asset('storage/...')).
                    if ($table === 'gym_classes' && $column === 'image_path') {
                        $refs[$path]['disks'][] = 'public';
                    }

                    $refs[$path]['sources'][] = $table . '.' . $column;
                }
            }
        }

        foreach ($this->collectPlainPathFileReferences($gymId) as $file) {
            $path = ltrim(trim($file['path']), '/');
            if ($path === '' || in_array($path, self::SKIP_FILE_PATHS, true)) {
                continue;
            }

            if (!isset($refs[$path])) {
                $refs[$path] = [
                    'path' => $path,
                    'from_s3_key' => false,
                    'sources' => [],
                ];
            }

            if ($file['disk'] !== '') {
                $refs[$path]['disks'][] = $file['disk'];
            }

            $refs[$path]['sources'][] = $file['source'];
        }

        return array_values($refs);
    }

    /**
     * Files the `*_path` / `s3_key` naming rule above does not match: members' ID proofs,
     * waivers and medical certificates (user_documents.path), Reach email attachments
     * (reach_conversation_attachments.path), support attachments (a JSON column) and the
     * receipt logo (gym settings). Their rows go with the gym, so without this the files
     * would stay on disk with nothing pointing at them.
     *
     * Rows are matched through their owner as well as their own gym_id, because both
     * tables allow a null gym_id and those rows still disappear through the FK cascade
     * from the gym's users or conversations.
     *
     * @return array<int,array{path:string,disk:string,source:string}>
     */
    private function collectPlainPathFileReferences(int $gymId): array
    {
        $files = [];

        if (Schema::hasTable('user_documents') && Schema::hasColumn('user_documents', 'path')) {
            $rows = DB::table('user_documents')
                ->where(function ($query) use ($gymId) {
                    $query->where('gym_id', $gymId)
                        ->orWhereIn('user_id', DB::table('users')->select('id')->where('gym_id', $gymId));
                })
                ->pluck('path');

            foreach ($rows as $path) {
                if (is_string($path)) {
                    // AdminUserController::storeDocument always writes to the local disk.
                    $files[] = ['path' => $path, 'disk' => 'local', 'source' => 'user_documents.path'];
                }
            }
        }

        if (Schema::hasTable('reach_conversation_attachments') && Schema::hasColumn('reach_conversation_attachments', 'path')) {
            $hasDisk = Schema::hasColumn('reach_conversation_attachments', 'disk');
            $query = DB::table('reach_conversation_attachments')->where('gym_id', $gymId);

            if (Schema::hasTable('reach_conversation_messages')) {
                $messageIds = DB::table('reach_conversation_messages')->select('id')->where('gym_id', $gymId);
                if (Schema::hasTable('reach_conversations')) {
                    $messageIds->orWhereIn(
                        'reach_conversation_id',
                        DB::table('reach_conversations')->select('id')->where('gym_id', $gymId)
                    );
                }
                $query->orWhereIn('reach_conversation_message_id', $messageIds);
            }

            $rows = $query->get($hasDisk ? ['path', 'disk'] : ['path']);
            foreach ($rows as $row) {
                if (!is_string($row->path ?? null)) {
                    continue;
                }

                $files[] = [
                    'path' => $row->path,
                    'disk' => $hasDisk && is_string($row->disk ?? null) ? $row->disk : '',
                    'source' => 'reach_conversation_attachments.path',
                ];
            }
        }

        // Files attached to support tickets and member support cases. They sit on the
        // public disk, where anyone with the link can download them, and are named only
        // in the messages' attachments JSON. The messages go with the gym's tickets, so
        // without this members' injury photos and documents stayed online after the gym
        // was deleted. Only paths in the folder StoresSupportTicketAttachments writes to.
        if (Schema::hasTable('support_tickets')
            && Schema::hasTable('support_ticket_messages')
            && Schema::hasColumn('support_ticket_messages', 'attachments')) {
            $messages = DB::table('support_ticket_messages as stm')
                ->join('support_tickets as st', 'st.id', '=', 'stm.support_ticket_id')
                ->where('st.gym_id', $gymId)
                ->whereNotNull('stm.attachments')
                ->pluck('stm.attachments');

            foreach ($messages as $raw) {
                $attachments = is_string($raw) ? json_decode($raw, true) : $raw;
                if (!is_array($attachments)) {
                    continue;
                }

                foreach ($attachments as $attachment) {
                    $path = is_array($attachment) && is_string($attachment['path'] ?? null)
                        ? ltrim(trim($attachment['path']), '/')
                        : '';
                    if (!str_starts_with($path, 'support-tickets/') || str_contains($path, '..')) {
                        continue;
                    }

                    $disk = is_string($attachment['disk'] ?? null) && trim($attachment['disk']) !== ''
                        ? trim($attachment['disk'])
                        : 'public';

                    $files[] = ['path' => $path, 'disk' => $disk, 'source' => 'support_ticket_messages.attachments'];
                }
            }
        }

        // The till's receipt logo is named in the gym's settings, not in a column, so the
        // naming rule above never saw it: deleting the gym left it on disk, and a move did
        // not list it among the files kept on the old node.
        $rawSettings = DB::table('gyms')->where('id', $gymId)->value('settings');
        $settings = is_string($rawSettings) ? json_decode($rawSettings, true) : $rawSettings;
        $receiptLogo = is_array($settings) ? data_get($settings, 'pos.receipt.logo_path') : null;
        if (is_string($receiptLogo) && trim($receiptLogo) !== '' && !str_contains($receiptLogo, '..')) {
            // PosSettingsController writes it to the local disk.
            $files[] = ['path' => $receiptLogo, 'disk' => 'local', 'source' => 'gyms.settings.pos.receipt.logo_path'];
        }

        return $files;
    }

    /**
     * @param array<int,array{path:string,from_s3_key:bool,sources:array<int,string>,disks?:array<int,string>}> $fileReferences
     * @return array{
     *   success: bool,
     *   total_paths: int,
     *   deleted_paths: int,
     *   missing_paths: int,
     *   failed_paths: array<int,array<string,mixed>>
     * }
     */
    private function purgeFileReferences(array $fileReferences): array
    {
        $deletedPaths = 0;
        $missingPaths = 0;
        $failedPaths = [];

        foreach ($fileReferences as $ref) {
            $path = (string) ($ref['path'] ?? '');
            if ($path === '') {
                continue;
            }

            $variants = $this->pathVariants($path);
            $diskNames = $this->resolveCandidateDisks(
                (bool) ($ref['from_s3_key'] ?? false),
                is_array($ref['disks'] ?? null) ? $ref['disks'] : []
            );

            $foundOnAny = false;
            $failedOnAny = false;
            $failureMessages = [];
            $deletedOnAny = false;

            foreach ($diskNames as $diskName) {
                $result = $this->deletePathFromDisk($diskName, $variants);
                if ($result['found']) {
                    $foundOnAny = true;
                }
                if ($result['deleted']) {
                    $deletedOnAny = true;
                }
                if ($result['failed']) {
                    $failedOnAny = true;
                    $failureMessages[] = $diskName . ': ' . (string) ($result['message'] ?? 'delete failed');
                }
            }

            if ($failedOnAny) {
                $failedPaths[] = [
                    'path' => $path,
                    'sources' => $ref['sources'] ?? [],
                    'message' => implode(' | ', $failureMessages),
                ];
                continue;
            }

            if ($deletedOnAny) {
                $deletedPaths++;
                continue;
            }

            if (!$foundOnAny) {
                $missingPaths++;
            }
        }

        return [
            'success' => $failedPaths === [],
            'total_paths' => count($fileReferences),
            'deleted_paths' => $deletedPaths,
            'missing_paths' => $missingPaths,
            'failed_paths' => $failedPaths,
        ];
    }

    /**
     * @param array<int,string> $variants
     * @return array{found: bool, deleted: bool, failed: bool, message?: string}
     */
    private function deletePathFromDisk(string $diskName, array $variants): array
    {
        try {
            $disk = Storage::disk($diskName);
        } catch (\Throwable) {
            return ['found' => false, 'deleted' => false, 'failed' => false];
        }

        $found = false;
        $deleted = false;
        $failures = [];

        foreach ($variants as $variant) {
            if ($variant === '') {
                continue;
            }

            try {
                if (!$disk->exists($variant)) {
                    continue;
                }

                $found = true;
                if ($disk->delete($variant)) {
                    $deleted = true;
                } else {
                    $failures[] = "delete returned false for '{$variant}'";
                }
            } catch (\Throwable $e) {
                $failures[] = "error for '{$variant}': " . $e->getMessage();
            }
        }

        if ($failures !== []) {
            return [
                'found' => $found,
                'deleted' => $deleted,
                'failed' => true,
                'message' => implode('; ', $failures),
            ];
        }

        return ['found' => $found, 'deleted' => $deleted, 'failed' => false];
    }

    /**
     * @return array<int,string>
     */
    private function resolveCandidateDisks(bool $fromS3Key, array $recordedDisks = []): array
    {
        // A row that records its own disk (Reach attachments) is checked there too.
        $disks = array_merge(['local'], $recordedDisks);

        if ($fromS3Key) {
            $media = config('filesystems.media');
            if (is_string($media) && $media !== '') {
                $disks[] = $media;
            }
            $disks[] = 's3';
            $disks[] = 'gym-media';
        }

        return array_values(array_unique(array_filter($disks, fn ($disk) => is_string($disk) && $disk !== '')));
    }

    /**
     * @return array<int,string>
     */
    private function pathVariants(string $path): array
    {
        $normalized = ltrim($path, '/');
        $variants = [$normalized];

        if (str_starts_with($normalized, 'gym-media/')) {
            $variants[] = substr($normalized, strlen('gym-media/'));
        }

        return array_values(array_unique(array_filter($variants, fn (string $variant): bool => $variant !== '')));
    }
}
