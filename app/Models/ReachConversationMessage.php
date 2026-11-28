<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ReachConversationMessage extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'reach_conversation_id',
        'uuid',
        'direction',
        'kind',
        'event_type',
        'from_email',
        'from_name',
        'to_addresses',
        'cc_addresses',
        'bcc_addresses',
        'reply_to_addresses',
        'subject',
        'text_body',
        'html_body',
        'provider_message_id',
        'message_id_header',
        'in_reply_to_header',
        'references_header',
        'metadata',
        'created_by_user_id',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'to_addresses' => 'array',
            'cc_addresses' => 'array',
            'bcc_addresses' => 'array',
            'reply_to_addresses' => 'array',
            'metadata' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $message): void {
            if (empty($message->uuid)) {
                $message->uuid = (string) Str::uuid();
            }
        });
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ReachConversation::class, 'reach_conversation_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ReachConversationAttachment::class, 'reach_conversation_message_id');
    }
}
