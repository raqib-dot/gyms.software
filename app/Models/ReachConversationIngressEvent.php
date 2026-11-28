<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ReachConversationIngressEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'gym_id',
        'scope',
        'provider_message_id',
        'status',
        'route_status',
        'event_type',
        'inbound_mode',
        'inbound_domain',
        'recipient_email',
        'matched_conversation_uuid',
        'bucket',
        'object_key',
        'source_node_uuid',
        'spam_verdict',
        'virus_verdict',
        'mail_metadata',
        'receipt_metadata',
        'attempts',
        'last_error',
        'queued_at',
        'processed_at',
        'raw_deleted_at',
        'next_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'mail_metadata' => 'array',
            'receipt_metadata' => 'array',
            'queued_at' => 'datetime',
            'processed_at' => 'datetime',
            'raw_deleted_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $event): void {
            if (empty($event->uuid)) {
                $event->uuid = (string) Str::uuid();
            }
        });
    }
}
