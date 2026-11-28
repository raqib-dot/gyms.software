<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ReachConversation extends Model
{
    use HasFactory, BelongsToGym, SoftDeletes;

    protected $fillable = [
        'gym_id',
        'uuid',
        'scope',
        'customer_id',
        'inbound_mode',
        'inbound_domain',
        'recipient_email',
        'alias_local_part',
        'external_email',
        'external_name',
        'subject',
        'preview',
        'folder',
        'deleted_from_folder',
        'status',
        'priority',
        'category',
        'assigned_to',
        'is_read',
        'is_starred',
        'is_snoozed',
        'snoozed_until',
        'sla_due_at',
        'first_response_at',
        'unread_count',
        'has_events',
        'is_open',
        'created_by_user_id',
        'last_message_at',
        'last_event_at',
        'last_inbound_at',
    ];

    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
            'is_starred' => 'boolean',
            'is_snoozed' => 'boolean',
            'has_events' => 'boolean',
            'is_open' => 'boolean',
            'snoozed_until' => 'datetime',
            'sla_due_at' => 'datetime',
            'first_response_at' => 'datetime',
            'last_message_at' => 'datetime',
            'last_event_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $conversation): void {
            if (empty($conversation->uuid)) {
                $conversation->uuid = (string) Str::uuid();
            }
        });
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ReachConversationMessage::class, 'reach_conversation_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Gym::class, 'customer_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function folders(): BelongsToMany
    {
        return $this->belongsToMany(
            ConversationFolder::class,
            'conversation_folder_conversation',
            'conversation_id',
            'folder_id'
        )->withTimestamps();
    }

    public function attachments(): HasManyThrough
    {
        return $this->hasManyThrough(
            ReachConversationAttachment::class,
            ReachConversationMessage::class,
            'reach_conversation_id',
            'reach_conversation_message_id'
        );
    }
}
