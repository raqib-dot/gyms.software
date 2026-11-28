<?php

namespace App\Services;

use App\Models\Gym;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Copies the files a gym move used to leave behind: members' documents (ID
 * proof, waivers, medical notes), Reach email attachments and raw inbound
 * mail, class pictures and thumbnails, profile pictures, till pictures and the
 * receipt logo, support attachments, the gym's public website files, and
 * everything else in the gym's own folders. Their rows (for the receipt logo
 * and the website, the gym's settings) travel in the data package, so without
 * the files the new node shows broken documents and pictures, and the only
 * copy is lost when the old node is cleared by hand. Member photos, check-in
 * pictures and logos also go through the photo package, which points their
 * rows at the new folder; the folder sweep here checks they all arrived.
 *
 * The source sends the files in pages (row id order, capped in bytes), so a gym
 * with many large documents never has to fit in one request. The target writes
 * each file where its own row points and never over a different file, so a
 * retry writes the same file to the same place.
 */
class TenantFileTransferService
{
    public const KIND_USER_DOCUMENTS = 'user_documents';

    public const KIND_REACH_ATTACHMENTS = 'reach_attachments';

    public const KIND_CLASS_IMAGES = 'class_images';

    public const KIND_USER_AVATARS = 'user_avatars';

    public const KIND_POS_PRODUCT_IMAGES = 'pos_product_images';

    public const KIND_POS_RECEIPT_LOGO = 'pos_receipt_logo';

    public const KIND_CLASS_THUMBNAILS = 'class_thumbnails';

    public const KIND_PRODUCT_THUMBNAILS = 'product_thumbnails';

    public const KIND_PRODUCT_CATEGORY_IMAGES = 'product_category_images';

    public const KIND_SUPPORT_ATTACHMENTS = 'support_attachments';

    public const KIND_INBOUND_EMAILS = 'inbound_emails';

    public const KIND_GYM_FOLDERS = 'gym_folders';

    public const KIND_WEBSITE_MEDIA = 'website_media';

    // The folder sweep runs after the kinds with rows, so the files those
    // already put in place are found there and not written again.
    public const KINDS = [
        self::KIND_USER_DOCUMENTS,
        self::KIND_REACH_ATTACHMENTS,
        self::KIND_CLASS_IMAGES,
        self::KIND_USER_AVATARS,
        self::KIND_POS_PRODUCT_IMAGES,
        self::KIND_POS_RECEIPT_LOGO,
        self::KIND_CLASS_THUMBNAILS,
        self::KIND_PRODUCT_THUMBNAILS,
        self::KIND_PRODUCT_CATEGORY_IMAGES,
        self::KIND_SUPPORT_ATTACHMENTS,
        self::KIND_INBOUND_EMAILS,
        self::KIND_GYM_FOLDERS,
        self::KIND_WEBSITE_MEDIA,
    ];

    /** How the move log names each kind. */
    public const LABELS = [
        self::KIND_USER_DOCUMENTS => 'member documents',
        self::KIND_REACH_ATTACHMENTS => 'email attachments',
        self::KIND_CLASS_IMAGES => 'class pictures',
        self::KIND_USER_AVATARS => 'profile pictures',
        self::KIND_POS_PRODUCT_IMAGES => 'till product pictures',
        self::KIND_POS_RECEIPT_LOGO => 'receipt logos',
        self::KIND_CLASS_THUMBNAILS => 'class thumbnails',
        self::KIND_PRODUCT_THUMBNAILS => 'till product thumbnails',
        self::KIND_PRODUCT_CATEGORY_IMAGES => 'till category pictures',
        self::KIND_SUPPORT_ATTACHMENTS => 'support attachments',
        self::KIND_INBOUND_EMAILS => 'raw inbound emails',
        self::KIND_GYM_FOLDERS => "files in the gym's own folders",
        self::KIND_WEBSITE_MEDIA => 'website pictures and icons',
    ];

    /**
     * Pictures served from the public disk at the path their row names, which
     * has no gym id in it, so they keep that path. Nothing in the app uploads
     * them today, but rows that have them (from imports) show them.
     */
    private const PUBLIC_COLUMN_KINDS = [
        self::KIND_CLASS_THUMBNAILS => ['gym_classes', 'thumbnail_path'],
        self::KIND_PRODUCT_THUMBNAILS => ['products', 'thumbnail_path'],
        self::KIND_PRODUCT_CATEGORY_IMAGES => ['product_categories', 'image_path'],
    ];

    /**
     * The gym's own folders on the local disk, each named after its id on the
     * node: logos, till pictures and check-in pictures under gyms/<id>, member
     * photos, older check-in pictures, and the fingerprint reader's log sync
     * state. The sweep copies everything in them, named by a record or not.
     */
    public const GYM_FOLDERS = ['gyms', 'member-photos', 'webcam-captures', 'fingerprint-log-sync'];

    /**
     * Every column that names a file in the gym's folders, and how its rows
     * belong to the gym. After the sweep puts a file in this gym's folder
     * here, any of these that still names the old folder names the copy.
     */
    private const GYM_FOLDER_COLUMNS = [
        ['gyms', 'logo_path', 'id'],
        ['gyms', 'logo_light_path', 'id'],
        ['gyms', 'banner_path', 'id'],
        ['users', 'photo_path', 'gym_id'],
        ['users', 'avatar_path', 'gym_id'],
        ['webcam_captures', 'local_path', 'gym_id'],
        ['webcam_captures', 's3_key', 'gym_id'],
        ['gym_classes', 'image_path', 'gym_id'],
        ['gym_classes', 'thumbnail_path', 'gym_id'],
        ['products', 'image_path', 'gym_id'],
        ['products', 'thumbnail_path', 'gym_id'],
        ['product_categories', 'image_path', 'gym_id'],
        ['user_documents', 'path', 'gym_id'],
        ['reach_conversation_attachments', 'path', 'gym_id'],
    ];

    /** The gym's JSON settings columns, which can name a file too (the receipt logo does). */
    private const GYM_SETTINGS_COLUMNS = ['settings', 'kiosk_settings', 'notification_settings'];

    // A support message's attachments share its row id, so each one gets a
    // slot of its own in the page cursor: message id × slots + position.
    private const ATTACHMENT_SLOTS = 1000;

    private const INBOUND_EMAIL_BUCKET = 'local-mailcow';

    // Raw bytes per page. Base64 adds a third, so a full page stays near 5.5 MB,
    // under the 8 MB request body PHP allows out of the box. A single bigger
    // file (documents go up to 10 MB) still goes, on its own page.
    public const PAGE_BYTES = 4 * 1024 * 1024;

    private const PAGE_ROWS = 200;

    /** @var array<string, bool> which table columns this node has */
    private array $columnExists = [];

    public function __construct(
        private TenantWebsiteMedia $websiteMedia = new TenantWebsiteMedia,
    ) {}

    public function isKind(string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /**
     * One page of the gym's files of one kind on this (source) node, after row $afterId.
     * Rows whose file is not on this disk are counted in `missing`: there is nothing to copy.
     *
     * @return array{files: list<array<string,mixed>>, missing: int, next_after_id: int|null}
     */
    public function exportPage(Gym $gym, string $kind, int $afterId, int $maxBytes = self::PAGE_BYTES): array
    {
        $rows = $this->sourceRows((int) $gym->id, $kind, max(0, $afterId));

        $files = [];
        $missing = 0;
        $bytes = 0;
        $lastId = $afterId;
        $pageFull = false;

        foreach ($rows as $row) {
            $path = $this->safePath($row->path ?? null);
            $diskName = $this->sourceDiskName($kind, $row);
            $disk = $path !== null ? $this->disk($diskName) : null;

            if ($path === null || $disk === null || ! $disk->exists($path)) {
                $missing++;
                $lastId = (int) $row->id;

                continue;
            }

            if ($files !== [] && $bytes + (int) $disk->size($path) > $maxBytes) {
                $pageFull = true;

                break;
            }

            $contents = (string) $disk->get($path);
            $entry = [
                'row_id' => (int) $row->id,
                'disk' => $diskName,
                'path' => $path,
                'sha1' => sha1($contents),
                'data' => base64_encode($contents),
            ];
            if (isset($row->user_uuid) && is_string($row->user_uuid) && $row->user_uuid !== '') {
                $entry['user_uuid'] = $row->user_uuid;
            }

            $files[] = $entry;
            $bytes += strlen($contents);
            $lastId = (int) $row->id;
        }

        $more = $pageFull || $rows->count() >= self::PAGE_ROWS;

        return [
            'files' => $files,
            'missing' => $missing,
            'next_after_id' => $more ? $lastId : null,
        ];
    }

    /**
     * Save one page of files on this (target) node. Each file goes where this
     * node's own row points, never where the payload says, and the row follows
     * it when the path has to change. Website files go to the gym's own
     * website folder here and the website settings follow them. A dry run
     * says where each file would go and writes nothing.
     *
     * @param  array<int,mixed>  $entries
     * @return array{
     *   copied: int,
     *   failed: list<array{path: string, reason: string}>,
     *   files: list<array{path: string, destination: string, action: string}>,
     *   settings_changed: list<string>
     * }
     */
    public function importPage(Gym $gym, string $kind, array $entries, bool $dryRun = false): array
    {
        if ($kind === self::KIND_WEBSITE_MEDIA) {
            return $this->importWebsiteMediaPage($gym, $entries, $dryRun);
        }

        $copied = 0;
        $failed = [];
        $files = [];
        $settingsChanged = [];

        foreach ($entries as $entry) {
            $path = is_array($entry) ? $this->safePath($entry['path'] ?? null) : null;

            try {
                $placed = is_array($entry) ? $this->importOne($gym, $kind, $entry, $path, $dryRun) : 'The file details are missing.';
            } catch (\Throwable $e) {
                $placed = 'Could not save the file: '.mb_substr($e->getMessage(), 0, 200);
            }

            if (is_array($placed)) {
                $copied++;
                $files[] = ['path' => (string) $path, 'destination' => $placed['destination'], 'action' => $placed['action']];
                $settingsChanged = array_merge($settingsChanged, $placed['settings_changed']);
            } else {
                $failed[] = ['path' => (string) ($path ?? ''), 'reason' => $placed];
            }
        }

        return [
            'copied' => $copied,
            'failed' => $failed,
            'files' => $files,
            'settings_changed' => array_values(array_unique($settingsChanged)),
        ];
    }

    /**
     * @param  array<string,mixed>  $entry
     * @return array{destination: string, action: string, settings_changed: list<string>}|string where the file is (or would go), or why it cannot
     */
    private function importOne(Gym $gym, string $kind, array $entry, ?string $path, bool $dryRun): array|string
    {
        if ($path === null) {
            return 'The file path is not valid.';
        }

        $bytes = $this->receivedBytes($entry);
        if ($bytes === null) {
            return 'The file did not arrive intact.';
        }
        $sha1 = sha1($bytes);

        $target = $this->targetRows($gym, $kind, $entry, $path, $sha1);
        if (is_string($target)) {
            return $target;
        }

        $disk = $this->disk($target['disk']);
        if ($disk === null) {
            return "The storage disk \"{$target['disk']}\" is not set up on this node.";
        }

        $plan = $this->plannedPlacement($disk, $target['preferred'], $sha1);
        if ($plan === null) {
            return 'Could not save the file.';
        }

        if ($dryRun) {
            return $plan + ['settings_changed' => []];
        }

        if ($plan['action'] === 'copy' && $this->placeFile($disk, $plan['destination'], $bytes, $sha1) !== $plan['destination']) {
            return 'Could not save the file.';
        }

        $changed = ($target['point_rows_at'])($plan['destination']);

        return $plan + ['settings_changed' => is_array($changed) ? array_values($changed) : []];
    }

    /**
     * The file's bytes, or null when they did not arrive as they left.
     *
     * @param  array<string,mixed>  $entry
     */
    private function receivedBytes(array $entry): ?string
    {
        $bytes = base64_decode((string) ($entry['data'] ?? ''), true);
        $expectedSha1 = is_string($entry['sha1'] ?? null) ? $entry['sha1'] : '';
        if ($bytes === false || ($expectedSha1 !== '' && ! hash_equals($expectedSha1, sha1($bytes)))) {
            return null;
        }

        return $bytes;
    }

    /**
     * Website files have no rows of their own. Each goes to the same place in
     * this gym's website folder here, and then every website setting that
     * named it (or the folder it is in) names the copy. A setting is only
     * changed once its file is in place, so one that did not arrive keeps
     * the address it had.
     *
     * In a dry run nothing is written: the settings are changed in memory
     * only, so each change is reported once.
     *
     * @param  array<int,mixed>  $entries
     * @return array{
     *   copied: int,
     *   failed: list<array{path: string, reason: string}>,
     *   files: list<array{path: string, destination: string, action: string}>,
     *   settings_changed: list<string>
     * }
     */
    private function importWebsiteMediaPage(Gym $gym, array $entries, bool $dryRun): array
    {
        $gymId = (int) $gym->id;
        $copied = 0;
        $failed = [];
        $files = [];
        $settingsChanged = [];
        $settings = $dryRun ? $this->gymSettings($gymId) : [];

        foreach ($entries as $entry) {
            $path = is_array($entry) ? $this->safePath($entry['path'] ?? null) : null;

            try {
                $placed = is_array($entry)
                    ? $this->placeWebsiteFile($gymId, $entry, $path, $dryRun)
                    : 'The file details are missing.';

                if (is_array($placed)) {
                    if ($dryRun) {
                        $rewrite = $this->websiteMedia->rewriteSettings($settings, (string) $path, $placed['destination']);
                        $settings = $rewrite['settings'];
                        $changed = $rewrite['changed'];
                    } else {
                        $changed = $this->websiteMedia->pointSettingsAt($gymId, (string) $path, $placed['destination']);
                    }
                    $settingsChanged = array_merge($settingsChanged, $changed);
                }
            } catch (\Throwable $e) {
                $placed = 'Could not save the file: '.mb_substr($e->getMessage(), 0, 200);
            }

            if (is_array($placed)) {
                $copied++;
                $files[] = ['path' => (string) $path] + $placed;
            } else {
                $failed[] = ['path' => (string) ($path ?? ''), 'reason' => $placed];
            }
        }

        return [
            'copied' => $copied,
            'failed' => $failed,
            'files' => $files,
            'settings_changed' => array_values(array_unique($settingsChanged)),
        ];
    }

    /**
     * Put one website file in this gym's website folder. A text file that
     * names other files in the folder (the web manifest) names them here.
     *
     * @param  array<string,mixed>  $entry
     * @return array{destination: string, action: string}|string where the file is (or would go), or why it cannot
     */
    private function placeWebsiteFile(int $gymId, array $entry, ?string $path, bool $dryRun): array|string
    {
        if ($path === null) {
            return 'The file path is not valid.';
        }

        $source = $this->websiteMedia->parsePath($path);
        $preferred = $this->websiteMedia->targetPath($path, $gymId);
        if ($source === null || $preferred === null) {
            return "The file is not in a gym's website folder.";
        }

        $bytes = $this->receivedBytes($entry);
        if ($bytes === null) {
            return 'The file did not arrive intact.';
        }

        $disk = $this->disk(TenantWebsiteMedia::DISK);
        if ($disk === null) {
            return 'The storage disk "'.TenantWebsiteMedia::DISK.'" is not set up on this node.';
        }

        $bytes = $this->websiteMedia->rewriteContents($preferred, $bytes, $source['gym_id'], $gymId);
        $sha1 = sha1($bytes);

        $plan = $this->plannedPlacement($disk, $preferred, $sha1);
        if ($plan === null) {
            return 'Different files already have this name on this node.';
        }

        if (! $dryRun && $plan['action'] === 'copy' && $this->placeFile($disk, $plan['destination'], $bytes, $sha1) !== $plan['destination']) {
            return 'Could not save the file.';
        }

        return $plan;
    }

    /**
     * The gym's settings on this node.
     *
     * @return array<string,mixed>
     */
    private function gymSettings(int $gymId): array
    {
        $raw = DB::table('gyms')->where('id', $gymId)->value('settings');
        $settings = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($settings) ? $settings : [];
    }

    /**
     * The rows on this node that the file belongs to, where it should go, and
     * how to point them at the place it was saved. A string is why none match.
     *
     * @param  array<string,mixed>  $entry
     * @return array{disk: string, preferred: string, point_rows_at: \Closure(string): mixed}|string
     */
    private function targetRows(Gym $gym, string $kind, array $entry, string $path, string $sha1): array|string
    {
        $gymId = (int) $gym->id;

        switch ($kind) {
            case self::KIND_USER_DOCUMENTS:
                $userId = $this->gymUserId($gymId, $entry);
                if ($userId === null) {
                    return 'The member is not on this node.';
                }

                // Documents live in a folder per member id, and ids change in a move.
                // Keep the file in its member's own folder here, so it never sits in
                // the folder of whoever has that id on this node.
                $preferred = 'user-documents/'.$userId.'/'.basename($path);
                $ids = DB::table('user_documents')
                    ->where('gym_id', $gymId)
                    ->where('user_id', $userId)
                    ->whereIn('path', $this->pathCandidates([$path, $preferred], $sha1))
                    ->pluck('id')
                    ->all();
                if ($ids === []) {
                    return 'The document record is not on this node.';
                }

                return [
                    'disk' => 'local',
                    'preferred' => $preferred,
                    'point_rows_at' => fn (string $destination) => DB::table('user_documents')
                        ->whereIn('id', $ids)
                        ->where('path', '!=', $destination)
                        ->update(['path' => $destination]),
                ];

            case self::KIND_REACH_ATTACHMENTS:
                // Row uuids are made new on import, so the attachment is found by its path.
                $rows = DB::table('reach_conversation_attachments')
                    ->where('gym_id', $gymId)
                    ->whereIn('path', $this->pathCandidates([$path], $sha1))
                    ->orderBy('id')
                    ->get(['id', 'disk']);
                if ($rows->isEmpty()) {
                    return 'The email attachment record is not on this node.';
                }

                $ids = $rows->pluck('id')->all();
                $diskName = trim((string) ($rows->first()->disk ?? ''));

                return [
                    'disk' => $diskName !== '' ? $diskName : 'local',
                    'preferred' => $path,
                    'point_rows_at' => fn (string $destination) => DB::table('reach_conversation_attachments')
                        ->whereIn('id', $ids)
                        ->where('path', '!=', $destination)
                        ->update(['path' => $destination]),
                ];

            case self::KIND_CLASS_IMAGES:
                $ids = DB::table('gym_classes')
                    ->where('gym_id', $gymId)
                    ->whereIn('image_path', $this->pathCandidates([$path], $sha1))
                    ->pluck('id')
                    ->all();
                if ($ids === []) {
                    return 'No class on this node uses this picture.';
                }

                return [
                    'disk' => 'public',
                    'preferred' => $path,
                    'point_rows_at' => fn (string $destination) => DB::table('gym_classes')
                        ->whereIn('id', $ids)
                        ->where('image_path', '!=', $destination)
                        ->update(['image_path' => $destination]),
                ];

            case self::KIND_USER_AVATARS:
                $userId = $this->gymUserId($gymId, $entry);
                if ($userId === null) {
                    return 'The member is not on this node.';
                }

                $uses = DB::table('users')
                    ->where('id', $userId)
                    ->whereIn('avatar_path', $this->pathCandidates([$path], $sha1))
                    ->exists();
                if (! $uses) {
                    return 'The member has a different profile picture on this node.';
                }

                return [
                    'disk' => 'public',
                    'preferred' => $path,
                    'point_rows_at' => fn (string $destination) => DB::table('users')
                        ->where('id', $userId)
                        ->where('avatar_path', '!=', $destination)
                        ->update(['avatar_path' => $destination]),
                ];

            case self::KIND_POS_PRODUCT_IMAGES:
                // The till keeps pictures in a folder per gym id, and ids change in
                // a move. Keep the file in this gym's own folder here, where the
                // till's own upload puts it, never in the folder of whichever gym
                // has the old id on this node.
                $preferred = 'gyms/'.$gymId.'/pos/products/'.basename($path);
                $ids = DB::table('products')
                    ->where('gym_id', $gymId)
                    ->whereIn('image_path', $this->pathCandidates([$path, $preferred], $sha1))
                    ->pluck('id')
                    ->all();
                if ($ids === []) {
                    return 'No till product on this node uses this picture.';
                }

                return [
                    'disk' => 'local',
                    'preferred' => $preferred,
                    'point_rows_at' => fn (string $destination) => DB::table('products')
                        ->whereIn('id', $ids)
                        ->where('image_path', '!=', $destination)
                        ->update(['image_path' => $destination]),
                ];

            case self::KIND_POS_RECEIPT_LOGO:
                // Same folder rule as till pictures. The logo is named in the
                // gym's settings, not in a column of its own.
                $preferred = 'gyms/'.$gymId.'/'.PosSettingsPayload::LOGO_DIRECTORY.'/'.basename($path);
                $current = $this->receiptLogoPath($gymId);
                if ($current === null || ! in_array($current, $this->pathCandidates([$path, $preferred], $sha1), true)) {
                    return 'The gym has a different receipt logo on this node.';
                }

                return [
                    'disk' => 'local',
                    'preferred' => $preferred,
                    'point_rows_at' => fn (string $destination) => $this->pointReceiptLogoAt($gymId, $current, $destination),
                ];

            case self::KIND_CLASS_THUMBNAILS:
            case self::KIND_PRODUCT_THUMBNAILS:
            case self::KIND_PRODUCT_CATEGORY_IMAGES:
                [$table, $column] = self::PUBLIC_COLUMN_KINDS[$kind];
                if (! $this->hasColumn($table, $column)) {
                    return "This node has no {$table}.{$column} column.";
                }

                $ids = DB::table($table)
                    ->where('gym_id', $gymId)
                    ->whereIn($column, $this->pathCandidates([$path], $sha1))
                    ->pluck('id')
                    ->all();
                if ($ids === []) {
                    return 'No record on this node uses this picture.';
                }

                return [
                    'disk' => 'public',
                    'preferred' => $path,
                    'point_rows_at' => fn (string $destination) => DB::table($table)
                        ->whereIn('id', $ids)
                        ->where($column, '!=', $destination)
                        ->update([$column => $destination]),
                ];

            case self::KIND_SUPPORT_ATTACHMENTS:
                return $this->supportAttachmentTarget($gymId, $entry, $path, $sha1);

            case self::KIND_INBOUND_EMAILS:
                // Stored under a date and a fresh uuid, so the name is the
                // same on every node and the file keeps it.
                $ids = $this->hasColumn('reach_conversation_ingress_events', 'object_key')
                    ? DB::table('reach_conversation_ingress_events')
                        ->where('gym_id', $gymId)
                        ->where('bucket', self::INBOUND_EMAIL_BUCKET)
                        ->whereIn('object_key', $this->pathCandidates([$path], $sha1))
                        ->pluck('id')
                        ->all()
                    : [];
                if ($ids === []) {
                    return 'The inbound email record is not on this node.';
                }

                return [
                    'disk' => 'local',
                    'preferred' => $path,
                    'point_rows_at' => fn (string $destination) => DB::table('reach_conversation_ingress_events')
                        ->whereIn('id', $ids)
                        ->where('object_key', '!=', $destination)
                        ->update(['object_key' => $destination]),
                ];

            case self::KIND_GYM_FOLDERS:
                if (! preg_match('#^('.implode('|', array_map('preg_quote', self::GYM_FOLDERS)).')/\d+/(.+)$#', $path, $matches)) {
                    return "The file is not in one of the gym's own folders.";
                }

                // The same place in this gym's own folder here: the folder is
                // named after the gym's id, which changes in a move.
                return [
                    'disk' => 'local',
                    'preferred' => $matches[1].'/'.$gymId.'/'.$matches[2],
                    'point_rows_at' => fn (string $destination) => $this->pointGymReferencesAt($gymId, $path, $destination),
                ];
        }

        return 'Unknown kind of file.';
    }

    /**
     * A support attachment's message on this node, found by the file's path.
     * On the admin node the gym's tickets are its own synced copies, which
     * name the file by its full URL on the old node only, so that counts too.
     * The file goes in the folder of the ticket and message it belongs to here
     * (ids change in a move), and the message names it.
     *
     * @param  array<string,mixed>  $entry
     * @return array{disk: string, preferred: string, point_rows_at: \Closure(string): mixed}|string
     */
    private function supportAttachmentTarget(int $gymId, array $entry, string $path, string $sha1): array|string
    {
        if (! Schema::hasTable('support_tickets') || ! Schema::hasTable('support_ticket_messages')) {
            return 'This node has no support tickets.';
        }

        $diskName = is_string($entry['disk'] ?? null) && trim($entry['disk']) !== '' ? trim($entry['disk']) : 'public';
        $name = basename($path);
        $preferred = null;
        $matched = [];

        $messages = DB::table('support_ticket_messages as m')
            ->join('support_tickets as t', 't.id', '=', 'm.support_ticket_id')
            ->where('t.gym_id', $gymId)
            ->where('m.attachments', 'like', '%'.addcslashes($name, '%_\\').'%')
            ->orderBy('m.id')
            ->get(['m.id', 'm.support_ticket_id', 'm.attachments']);

        foreach ($messages as $message) {
            $attachments = json_decode((string) $message->attachments, true);
            if (! is_array($attachments)) {
                continue;
            }

            $ownPath = 'support-tickets/'.$message->support_ticket_id.'/messages/'.$message->id.'/'.$name;
            $candidates = $this->pathCandidates([$path, $ownPath], $sha1);
            foreach ($attachments as $attachment) {
                if (is_array($attachment) && $this->attachmentNames($attachment, $candidates)) {
                    $preferred ??= $ownPath;
                    $matched[(int) $message->id] = $candidates;

                    break;
                }
            }
        }

        if ($preferred === null) {
            return 'The support message is not on this node.';
        }

        return [
            'disk' => $diskName,
            'preferred' => $preferred,
            'point_rows_at' => fn (string $destination) => $this->pointSupportAttachmentsAt($matched, $diskName, $destination),
        ];
    }

    /**
     * Whether the attachment is the file at one of these paths: by its path,
     * or, when it has none, by the /storage URL it is linked by.
     *
     * @param  array<string,mixed>  $attachment
     * @param  list<string>  $candidates
     */
    private function attachmentNames(array $attachment, array $candidates): bool
    {
        $path = is_string($attachment['path'] ?? null) ? ltrim(trim($attachment['path']), '/') : '';
        if ($path !== '') {
            return in_array($path, $candidates, true);
        }

        $urlPath = is_string($attachment['url'] ?? null) ? (string) parse_url($attachment['url'], PHP_URL_PATH) : '';
        foreach ($candidates as $candidate) {
            if ($urlPath !== '' && str_ends_with($urlPath, '/storage/'.$candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Point each matched message's attachment at the saved file, with this
     * node's link to it. Written straight to the table, like the other kinds.
     *
     * @param  array<int, list<string>>  $matched  message id => the paths it may name the file by
     */
    private function pointSupportAttachmentsAt(array $matched, string $diskName, string $destination): void
    {
        $url = Storage::disk($diskName)->url($destination);

        foreach ($matched as $messageId => $candidates) {
            DB::transaction(function () use ($messageId, $candidates, $diskName, $destination, $url): void {
                $raw = DB::table('support_ticket_messages')->where('id', $messageId)->lockForUpdate()->value('attachments');
                $attachments = json_decode((string) $raw, true);
                if (! is_array($attachments)) {
                    return;
                }

                $changed = false;
                foreach ($attachments as $index => $attachment) {
                    if (! is_array($attachment) || ! $this->attachmentNames($attachment, $candidates)) {
                        continue;
                    }

                    if (($attachment['path'] ?? null) === $destination && ($attachment['url'] ?? null) === $url) {
                        continue;
                    }

                    $attachments[$index] = array_merge($attachment, ['disk' => $diskName, 'path' => $destination, 'url' => $url]);
                    $changed = true;
                }

                if ($changed) {
                    DB::table('support_ticket_messages')->where('id', $messageId)->update(['attachments' => json_encode($attachments)]);
                }
            });
        }
    }

    /**
     * After the sweep puts a file in this gym's folder, every column and
     * setting of this gym that still names the old path names the copy.
     * Rows that already name something else (another step moved them, or the
     * gym changed them since) are left alone.
     *
     * @return list<string> the settings that changed, as dot paths
     */
    private function pointGymReferencesAt(int $gymId, string $source, string $destination): array
    {
        if ($source === $destination) {
            return [];
        }

        foreach (self::GYM_FOLDER_COLUMNS as [$table, $column, $scope]) {
            if ($this->hasColumn($table, $column)) {
                DB::table($table)->where($scope, $gymId)->where($column, $source)->update([$column => $destination]);
            }
        }

        return DB::transaction(function () use ($gymId, $source, $destination): array {
            $columns = array_values(array_filter(self::GYM_SETTINGS_COLUMNS, fn (string $column): bool => $this->hasColumn('gyms', $column)));
            $row = $columns !== [] ? DB::table('gyms')->where('id', $gymId)->lockForUpdate()->first($columns) : null;
            if ($row === null) {
                return [];
            }

            $changed = [];
            $updates = [];
            foreach ($columns as $column) {
                $value = is_string($row->{$column}) ? json_decode($row->{$column}, true) : null;
                if (! is_array($value)) {
                    continue;
                }

                $keys = [];
                $value = $this->replaceExactString($value, $source, $destination, $column, $keys);
                if ($keys !== []) {
                    $updates[$column] = json_encode($value);
                    $changed = array_merge($changed, $keys);
                }
            }

            if ($updates !== []) {
                DB::table('gyms')->where('id', $gymId)->update($updates);
            }

            return $changed;
        });
    }

    /**
     * @param  array<mixed>  $tree
     * @param  list<string>  $keys
     * @return array<mixed>
     */
    private function replaceExactString(array $tree, string $from, string $to, string $prefix, array &$keys): array
    {
        foreach ($tree as $key => $value) {
            if (is_array($value)) {
                $tree[$key] = $this->replaceExactString($value, $from, $to, $prefix.'.'.$key, $keys);
            } elseif ($value === $from) {
                $tree[$key] = $to;
                $keys[] = $prefix.'.'.$key;
            }
        }

        return $tree;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->columnExists[$table.'.'.$column] ??= Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }

    /**
     * The receipt logo path in the gym's settings on this node, or null.
     */
    private function receiptLogoPath(int $gymId): ?string
    {
        $raw = DB::table('gyms')->where('id', $gymId)->value('settings');
        $settings = is_string($raw) ? json_decode($raw, true) : $raw;
        $path = is_array($settings) ? data_get($settings, 'pos.receipt.logo_path') : null;
        $path = is_string($path) ? trim($path) : '';

        return $path !== '' ? $path : null;
    }

    /**
     * Point the gym's receipt logo at the saved file, but only while the
     * settings still name the file this copy was for: an owner who uploads a
     * new logo in the meantime keeps theirs. Written straight to the table,
     * like the other kinds, so it does not start the gym's save side effects.
     */
    private function pointReceiptLogoAt(int $gymId, string $expected, string $destination): void
    {
        if ($expected === $destination) {
            return;
        }

        DB::transaction(function () use ($gymId, $expected, $destination): void {
            $raw = DB::table('gyms')->where('id', $gymId)->lockForUpdate()->value('settings');
            $settings = is_string($raw) ? json_decode($raw, true) : $raw;
            if (! is_array($settings) || trim((string) data_get($settings, 'pos.receipt.logo_path', '')) !== $expected) {
                return;
            }

            data_set($settings, 'pos.receipt.logo_path', $destination);
            DB::table('gyms')->where('id', $gymId)->update(['settings' => json_encode($settings)]);
        });
    }

    /**
     * Put the file at $preferred. When a different file already has that name,
     * never overwrite it (it may be another gym's): use a name made from the
     * file's own hash instead. A file already in place is left as it is.
     */
    private function placeFile(Filesystem $disk, string $preferred, string $bytes, string $sha1): ?string
    {
        $plan = $this->plannedPlacement($disk, $preferred, $sha1);
        if ($plan === null) {
            return null;
        }

        if ($plan['action'] === 'in_place') {
            return $plan['destination'];
        }

        $candidate = $plan['destination'];
        if ($disk->put($candidate, $bytes) && (int) $disk->size($candidate) === strlen($bytes)) {
            return $candidate;
        }

        return null;
    }

    /**
     * Where placeFile puts the file, without writing it: the file is already
     * there ("in_place"), or the name is free ("copy"). Null when different
     * files have both names.
     *
     * @return array{destination: string, action: string}|null
     */
    private function plannedPlacement(Filesystem $disk, string $preferred, string $sha1): ?array
    {
        foreach ([$preferred, $this->alternativePath($preferred, $sha1)] as $candidate) {
            if (! $disk->exists($candidate)) {
                return ['destination' => $candidate, 'action' => 'copy'];
            }

            if (sha1((string) $disk->get($candidate)) === $sha1) {
                return ['destination' => $candidate, 'action' => 'in_place'];
            }
        }

        return null;
    }

    /**
     * The paths a row may already hold for this file: the original, and the
     * places an earlier run of the copy may have moved it to.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function pathCandidates(array $paths, string $sha1): array
    {
        $candidates = [];
        foreach ($paths as $path) {
            $candidates[] = $path;
            $candidates[] = $this->alternativePath($path, $sha1);
        }

        return array_values(array_unique($candidates));
    }

    private function alternativePath(string $path, string $sha1): string
    {
        $directory = dirname($path);
        $name = pathinfo($path, PATHINFO_FILENAME);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $suffix = '-'.substr($sha1, 0, 12);

        if (str_ends_with($name, $suffix)) {
            return $path;
        }

        return ($directory !== '.' && $directory !== '' ? $directory.'/' : '')
            .$name.$suffix
            .($extension !== '' ? '.'.$extension : '');
    }

    /**
     * @param  array<string,mixed>  $entry
     */
    private function gymUserId(int $gymId, array $entry): ?int
    {
        $uuid = is_string($entry['user_uuid'] ?? null) ? trim($entry['user_uuid']) : '';
        if ($uuid === '') {
            return null;
        }

        $id = DB::table('users')->where('uuid', $uuid)->where('gym_id', $gymId)->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The rows this node would send, in id order. Only rows the data package
     * moves: the package skips deleted members, so their documents and
     * pictures have no row to land on over there.
     */
    private function sourceRows(int $gymId, string $kind, int $afterId): Collection
    {
        $query = null;
        $idColumn = 'id';
        $pathColumn = 'path';

        switch ($kind) {
            case self::KIND_USER_DOCUMENTS:
                if (! Schema::hasTable('user_documents')) {
                    return collect();
                }

                $query = DB::table('user_documents as d')
                    ->join('users as u', 'u.id', '=', 'd.user_id')
                    ->where('d.gym_id', $gymId)
                    ->where('u.gym_id', $gymId)
                    ->whereNull('u.deleted_at')
                    ->select(['d.id', 'd.path', 'u.uuid as user_uuid']);
                $idColumn = 'd.id';
                $pathColumn = 'd.path';
                break;

            case self::KIND_REACH_ATTACHMENTS:
                if (! Schema::hasTable('reach_conversation_attachments')) {
                    return collect();
                }

                $query = DB::table('reach_conversation_attachments')
                    ->where('gym_id', $gymId)
                    ->select(['id', 'path', 'disk']);
                break;

            case self::KIND_CLASS_IMAGES:
                if (! Schema::hasTable('gym_classes') || ! Schema::hasColumn('gym_classes', 'image_path')) {
                    return collect();
                }

                $query = DB::table('gym_classes')
                    ->where('gym_id', $gymId)
                    ->select(['id', 'image_path as path']);
                $pathColumn = 'image_path';
                break;

            case self::KIND_USER_AVATARS:
                $query = DB::table('users')
                    ->where('gym_id', $gymId)
                    ->whereNull('deleted_at')
                    ->select(['id', 'avatar_path as path', 'uuid as user_uuid']);
                $pathColumn = 'avatar_path';
                break;

            case self::KIND_POS_PRODUCT_IMAGES:
                if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'image_path')) {
                    return collect();
                }

                // Archived products too: the data package carries every product
                // row, and an archived product can be brought back.
                $query = DB::table('products')
                    ->where('gym_id', $gymId)
                    ->select(['id', 'image_path as path']);
                $pathColumn = 'image_path';
                break;

            case self::KIND_POS_RECEIPT_LOGO:
                // One file at most, named in the gym's settings. The gym's id
                // stands in for a row id, so paging works as for the rest.
                $path = $afterId < $gymId ? $this->receiptLogoPath($gymId) : null;

                return $path !== null ? collect([(object) ['id' => $gymId, 'path' => $path]]) : collect();

            case self::KIND_CLASS_THUMBNAILS:
            case self::KIND_PRODUCT_THUMBNAILS:
            case self::KIND_PRODUCT_CATEGORY_IMAGES:
                [$table, $pathColumn] = self::PUBLIC_COLUMN_KINDS[$kind];
                if (! $this->hasColumn($table, $pathColumn)) {
                    return collect();
                }

                // Every row the data package carries, archived ones too.
                $query = DB::table($table)
                    ->where('gym_id', $gymId)
                    ->select(['id', $pathColumn.' as path']);
                break;

            case self::KIND_SUPPORT_ATTACHMENTS:
                return $this->supportAttachmentRows($gymId, $afterId);

            case self::KIND_INBOUND_EMAILS:
                if (! $this->hasColumn('reach_conversation_ingress_events', 'object_key')) {
                    return collect();
                }

                $query = DB::table('reach_conversation_ingress_events')
                    ->where('gym_id', $gymId)
                    ->where('bucket', self::INBOUND_EMAIL_BUCKET)
                    ->select(['id', 'object_key as path']);
                $pathColumn = 'object_key';
                break;

            case self::KIND_GYM_FOLDERS:
                // Files, not rows: everything in the gym's own folders. A
                // file's place in the listing stands in for a row id.
                return $this->listedRows($this->gymFolderFiles($gymId), $afterId);

            case self::KIND_WEBSITE_MEDIA:
                // Everything in the gym's website folder, named in the
                // settings or not (the web manifest is named by its folder
                // only).
                return $this->listedRows($this->websiteMedia->files($gymId), $afterId);

            default:
                return collect();
        }

        return $query
            ->whereNotNull($pathColumn)
            ->where($pathColumn, '!=', '')
            ->where($idColumn, '>', $afterId)
            ->orderBy($idColumn)
            ->limit(self::PAGE_ROWS)
            ->get();
    }

    /**
     * Files listed from a folder, as rows: a file's place in the listing is
     * its id, so pages work as for the rest.
     *
     * @param  list<string>  $paths
     */
    private function listedRows(array $paths, int $afterId): Collection
    {
        return collect($paths)
            ->map(fn (string $path, int $index): object => (object) ['id' => $index + 1, 'path' => $path])
            ->filter(fn (object $row): bool => $row->id > $afterId)
            ->take(self::PAGE_ROWS)
            ->values();
    }

    /**
     * Every file in the gym's own folders on this node, in a fixed order.
     *
     * @return list<string>
     */
    private function gymFolderFiles(int $gymId): array
    {
        $disk = $this->disk('local');
        if ($disk === null) {
            return [];
        }

        $files = [];
        foreach (self::GYM_FOLDERS as $folder) {
            $directory = $folder.'/'.$gymId;
            if ($disk->exists($directory)) {
                array_push($files, ...$disk->allFiles($directory));
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Each attachment of the gym's support messages, one row per file. A
     * message's attachments share its id, so each takes its own slot in the
     * cursor (message id × slots + position) and a page never splits them.
     */
    private function supportAttachmentRows(int $gymId, int $afterId): Collection
    {
        if (! Schema::hasTable('support_tickets') || ! Schema::hasTable('support_ticket_messages')) {
            return collect();
        }

        $messages = DB::table('support_ticket_messages as m')
            ->join('support_tickets as t', 't.id', '=', 'm.support_ticket_id')
            ->where('t.gym_id', $gymId)
            ->whereNotNull('m.attachments')
            ->where('m.id', '>=', intdiv($afterId, self::ATTACHMENT_SLOTS))
            ->orderBy('m.id')
            ->get(['m.id', 'm.attachments']);

        $rows = [];
        foreach ($messages as $message) {
            $attachments = json_decode((string) $message->attachments, true);
            if (! is_array($attachments)) {
                continue;
            }

            foreach (array_values($attachments) as $position => $attachment) {
                $id = (int) $message->id * self::ATTACHMENT_SLOTS + min($position, self::ATTACHMENT_SLOTS - 1);
                $path = is_array($attachment) && is_string($attachment['path'] ?? null) ? trim($attachment['path']) : '';
                if ($id <= $afterId || $path === '') {
                    continue;
                }

                $disk = is_string($attachment['disk'] ?? null) && trim($attachment['disk']) !== '' ? trim($attachment['disk']) : 'public';
                $rows[] = (object) ['id' => $id, 'path' => $path, 'disk' => $disk];

                if (count($rows) >= self::PAGE_ROWS) {
                    return collect($rows);
                }
            }
        }

        return collect($rows);
    }

    private function sourceDiskName(string $kind, object $row): string
    {
        return match ($kind) {
            // AdminUserController::storeDocument always writes to the local disk.
            self::KIND_USER_DOCUMENTS => 'local',
            // The till's picture and logo uploads write to the local disk.
            self::KIND_POS_PRODUCT_IMAGES, self::KIND_POS_RECEIPT_LOGO => 'local',
            // Raw inbound mail and the gym's own folders are on the local disk too.
            self::KIND_INBOUND_EMAILS, self::KIND_GYM_FOLDERS => 'local',
            self::KIND_REACH_ATTACHMENTS, self::KIND_SUPPORT_ATTACHMENTS => trim((string) ($row->disk ?? '')) !== '' ? trim((string) $row->disk) : ($kind === self::KIND_SUPPORT_ATTACHMENTS ? 'public' : 'local'),
            // Served through asset('storage/...'), so they are on the public disk.
            default => 'public',
        };
    }

    private function disk(string $name): ?Filesystem
    {
        if ($name === '' || ! is_array(config('filesystems.disks.'.$name))) {
            return null;
        }

        try {
            return Storage::disk($name);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A relative path inside the disk, or null. The payload comes from another
     * node, so a path that climbs out of the disk is refused.
     */
    private function safePath(mixed $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $path = ltrim(trim(str_replace('\\', '/', $path)), '/');
        if ($path === '' || str_contains($path, "\0") || in_array('..', explode('/', $path), true)) {
            return null;
        }

        return $path;
    }
}
