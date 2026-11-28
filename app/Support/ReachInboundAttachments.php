<?php

namespace App\Support;

/**
 * Which files from an inbound email are kept on a Reach conversation, and the
 * name and type each one is stored under.
 *
 * Staff download these files from the app's own origin, so only types a
 * browser shows without running script are kept (the list support tickets
 * use). The extension and MIME type saved come from this list, never from the
 * sender, and a file's contents must match its name: HTML renamed to .txt is
 * dropped. The size limits stop one message from filling the disk or growing
 * the admin-to-client sync request past what a node accepts.
 *
 * One instance handles one message, because the count and total size limits
 * cover all of that message's files together.
 */
final class ReachInboundAttachments
{
    /** One file, decoded. The same 10 MB limit as files attached to a reply. */
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    /** Every kept file on one message together, decoded. */
    public const MAX_MESSAGE_BYTES = 15 * 1024 * 1024;

    public const MAX_FILES = 20;

    public const REASON_TOO_LARGE = 'too_large';

    public const REASON_TYPE_NOT_ALLOWED = 'type_not_allowed';

    public const REASON_TOO_MANY_FILES = 'too_many_files';

    public const REASON_MESSAGE_TOO_LARGE = 'message_too_large';

    /** Kept on the admin node but could not be sent on to the gym's node. */
    public const REASON_NOT_SYNCED = 'not_synced';

    /** Allowed extensions and the MIME type each is stored and served as. */
    private const STORED_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** Detected content types, and the extension a file of that type is saved under. */
    private const CONTENT_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    /** Text that may carry either name: a CSV is often detected as plain text. */
    private const TEXT_EXTENSIONS = ['txt', 'csv'];

    private const TEXT_CONTENT = ['text/plain', 'text/csv', 'application/csv'];

    /**
     * Word and Excel files are zip or compound-document containers inside.
     * Some real ones are detected only as that container, so for these names
     * a container is accepted too.
     */
    private const OFFICE_EXTENSIONS = ['doc', 'docx', 'xls', 'xlsx'];

    private const OFFICE_CONTAINERS = [
        'application/zip',
        'application/x-zip-compressed',
        'application/cdfv2',
        'application/x-ole-storage',
        'application/vnd.ms-office',
        'application/encrypted',
        'application/octet-stream',
    ];

    private int $keptCount = 0;

    private int $keptBytes = 0;

    /** @var list<array{filename: string, mime_type: string, size: int, reason: string}> */
    private array $dropped = [];

    /**
     * Decides whether one file is kept. `content` is null when the reader
     * stopped early because the file passed MAX_FILE_BYTES; `size` is the
     * full decoded size either way.
     *
     * @param  array{filename?: ?string, mime_type?: ?string, content_id?: ?string, disposition?: ?string, content: ?string, size: int}  $file
     * @return array{filename: string, extension: string, mime_type: string, content_id: ?string, disposition: string, is_inline: bool, content: string, size: int}|null
     */
    public function accept(array $file): ?array
    {
        $size = max(0, (int) $file['size']);
        $content = $file['content'];

        if ($content === null || $size > self::MAX_FILE_BYTES) {
            return $this->drop($file, $size, self::REASON_TOO_LARGE);
        }

        $extension = self::storedExtension($file['filename'] ?? null, $content);
        if ($extension === null) {
            return $this->drop($file, $size, self::REASON_TYPE_NOT_ALLOWED);
        }

        if ($this->keptCount >= self::MAX_FILES) {
            return $this->drop($file, $size, self::REASON_TOO_MANY_FILES);
        }

        if ($this->keptBytes + $size > self::MAX_MESSAGE_BYTES) {
            return $this->drop($file, $size, self::REASON_MESSAGE_TOO_LARGE);
        }

        $this->keptCount++;
        $this->keptBytes += $size;

        $disposition = strtolower(trim((string) ($file['disposition'] ?? ''))) === 'inline' ? 'inline' : 'attachment';

        return [
            'filename' => self::safeFilename($file['filename'] ?? null, $extension),
            'extension' => $extension,
            'mime_type' => self::STORED_TYPES[$extension],
            'content_id' => self::contentId($file['content_id'] ?? null),
            'disposition' => $disposition,
            'is_inline' => $disposition === 'inline',
            'content' => $content,
            'size' => $size,
        ];
    }

    /**
     * Files this message lost, for the log and the message's metadata.
     *
     * @return list<array{filename: string, mime_type: string, size: int, reason: string}>
     */
    public function dropped(): array
    {
        return $this->dropped;
    }

    /** Longest content_base64 a file within MAX_FILE_BYTES can have. */
    public static function maxBase64Length(): int
    {
        return 4 * (int) ceil(self::MAX_FILE_BYTES / 3);
    }

    /**
     * The extension to store a file under, always one from the allow-list,
     * or null when it is not kept. A name with any other extension (.exe,
     * .html, .svg, .zip) is refused whatever is inside it. Otherwise the
     * contents decide, so a picture named scan.pdf is stored as a picture.
     */
    public static function storedExtension(?string $filename, string $content): ?string
    {
        $nameExtension = strtolower(pathinfo(self::cleanName($filename), PATHINFO_EXTENSION));
        if ($nameExtension !== '' && ! isset(self::STORED_TYPES[$nameExtension])) {
            return null;
        }

        $detected = self::detectedType($content);

        if ($nameExtension !== '' && self::contentMatchesName($nameExtension, $detected)) {
            return $nameExtension;
        }

        return self::CONTENT_EXTENSIONS[$detected] ?? null;
    }

    /**
     * The name staff see and download the file as: no path, no control or
     * direction-override characters (which can show "exe.pdf" as "fdp.exe"),
     * nothing Windows refuses in a name, and the stored extension on the end.
     */
    public static function safeFilename(?string $filename, string $extension): string
    {
        $name = self::cleanName($filename);
        $base = $name !== '' ? trim((string) pathinfo($name, PATHINFO_FILENAME), ' .') : '';
        $base = mb_substr($base, 0, 150);

        return ($base !== '' ? $base : 'attachment').'.'.$extension;
    }

    private static function contentMatchesName(string $extension, string $detected): bool
    {
        if (in_array($extension, self::TEXT_EXTENSIONS, true)) {
            return in_array($detected, self::TEXT_CONTENT, true);
        }

        if (in_array($extension, self::OFFICE_EXTENSIONS, true) && in_array($detected, self::OFFICE_CONTAINERS, true)) {
            return true;
        }

        $contentExtension = self::CONTENT_EXTENSIONS[$detected] ?? null;

        return $contentExtension !== null
            && self::STORED_TYPES[$contentExtension] === self::STORED_TYPES[$extension];
    }

    private static function detectedType(string $content): string
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);

        return is_string($type) ? strtolower($type) : 'application/octet-stream';
    }

    private static function cleanName(?string $filename): string
    {
        $name = mb_scrub((string) $filename, 'UTF-8');
        $name = preg_replace('/[\p{Cc}\p{Cf}"*:<>?|]+/u', '', $name) ?? '';
        // Senders can put either path separator in a name; keep the last part.
        $name = preg_replace('~^.*[/\\\\]~su', '', $name) ?? '';
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';

        // Windows drops trailing dots and spaces, so "a.exe." would open as a.exe.
        return trim($name, ' .');
    }

    private static function contentId(?string $contentId): ?string
    {
        $contentId = trim((string) $contentId, " \t\n\r\0\x0B<>");

        return $contentId !== '' && strlen($contentId) <= 255 ? $contentId : null;
    }

    /**
     * @param  array<string,mixed>  $file
     */
    private function drop(array $file, int $size, string $reason): null
    {
        $this->dropped[] = [
            'filename' => mb_substr(self::cleanName($file['filename'] ?? null), 0, 150) ?: 'attachment',
            'mime_type' => mb_substr(strtolower(trim((string) ($file['mime_type'] ?? ''))), 0, 150),
            'size' => $size,
            'reason' => $reason,
        ];

        return null;
    }
}
