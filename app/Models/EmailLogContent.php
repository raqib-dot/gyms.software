<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The full sent MIME message behind one or more EmailLog rows.
 */
class EmailLogContent extends Model
{
    /**
     * Larger messages (usually big attachments) are not kept, so they cannot be resent.
     */
    public const MAX_RAW_BYTES = 5 * 1024 * 1024;

    protected $fillable = [
        'raw_mime',
        'size_bytes',
    ];

    protected $hidden = [
        'raw_mime',
    ];

    public static function storeRaw(string $rawMime): ?self
    {
        $size = strlen($rawMime);
        if ($size === 0 || $size > self::MAX_RAW_BYTES) {
            return null;
        }

        $compressed = gzencode($rawMime, 6);
        if ($compressed === false) {
            return null;
        }

        return static::query()->create([
            'raw_mime' => base64_encode($compressed),
            'size_bytes' => $size,
        ]);
    }

    public function rawMime(): ?string
    {
        $compressed = base64_decode((string) $this->raw_mime, true);
        if ($compressed === false) {
            return null;
        }

        $raw = gzdecode($compressed);

        return $raw === false ? null : $raw;
    }

    public function logs(): HasMany
    {
        return $this->hasMany(EmailLog::class);
    }
}
