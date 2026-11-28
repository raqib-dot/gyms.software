<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserDocument extends Model
{
    public const TYPE_IDENTITY = 'identity';
    public const TYPE_WAIVER = 'waiver';
    public const TYPE_MEDICAL = 'medical';
    public const TYPE_OTHER = 'other';

    public const TYPES = [
        self::TYPE_IDENTITY,
        self::TYPE_WAIVER,
        self::TYPE_MEDICAL,
        self::TYPE_OTHER,
    ];

    protected $fillable = [
        'user_id',
        'gym_id',
        'name',
        'type',
        'path',
        'mime_type',
        'size_bytes',
        'uploaded_by',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            self::TYPE_IDENTITY => 'Identity Document',
            self::TYPE_WAIVER => 'Waiver',
            self::TYPE_MEDICAL => 'Medical',
            default => 'Other',
        };
    }
}
