<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ReachConversationAttachment extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'reach_conversation_message_id',
        'uuid',
        'disk',
        'path',
        'filename',
        'mime_type',
        'size',
        'content_id',
        'disposition',
        'is_inline',
    ];

    protected function casts(): array
    {
        return [
            'is_inline' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $attachment): void {
            if (empty($attachment->uuid)) {
                $attachment->uuid = (string) Str::uuid();
            }
        });
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ReachConversationMessage::class, 'reach_conversation_message_id');
    }
}
