<?php

namespace App\Models;

use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One uploaded build of the Android kiosk wrapper app.
 *
 * Rows only ever exist on the admin node — client nodes read the published
 * list over the internal cluster API rather than holding their own copies.
 */
class KioskAppRelease extends Model
{
    /** Where uploaded builds live on the admin node's private disk. */
    public const STORAGE_DIRECTORY = 'kiosk-app-releases';

    /** The disk uploads are stored on. Private: downloads go through a controller. */
    public const STORAGE_DISK = 'local';

    protected $fillable = [
        'uuid',
        'terminal_type',
        'version_name',
        'version_code',
        'file_path',
        'file_name',
        'file_size',
        'file_hash',
        'release_notes',
        'min_android_version',
        'is_published',
        'published_at',
        'uploaded_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'version_code' => 'integer',
            'file_size' => 'integer',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'uploaded_by_user_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    /** Newest build first — Android's version code, not the display name. */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('version_code')->orderByDesc('id');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function terminalLabel(): string
    {
        return KioskLink::typeLabel($this->terminal_type);
    }

    public function appName(): string
    {
        return KioskAppFlavors::appName((string) $this->terminal_type);
    }

    /**
     * The name the browser saves the file as. Built from the flavor and
     * version rather than trusting whatever the admin's upload was called.
     */
    public function downloadFileName(): string
    {
        $flavor = KioskAppFlavors::gradleFlavor((string) $this->terminal_type);
        $version = preg_replace('/[^A-Za-z0-9._-]/', '', (string) $this->version_name) ?: 'build';

        return "gym-kiosk-{$flavor}-{$version}.apk";
    }

    /** File size as an owner reads it, e.g. "8.4 MB". */
    public function readableSize(): string
    {
        $bytes = (int) $this->file_size;

        if ($bytes >= 1024 * 1024) {
            return round($bytes / (1024 * 1024), 1).' MB';
        }

        if ($bytes >= 1024) {
            return round($bytes / 1024).' KB';
        }

        return $bytes.' bytes';
    }
}
