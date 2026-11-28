<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class SupportTicketMessage extends Model
{
    use HasFactory;

    private static ?bool $hasIsStaffReplyColumn = null;

    private static ?bool $hasIsInternalNoteColumn = null;

    protected $fillable = [
        'support_ticket_id',
        'user_id',
        'body',
        'is_admin_reply',
        'is_staff_reply',
        'is_internal_note',
        'attachments',
    ];

    protected function casts(): array
    {
        return [
            'is_admin_reply' => 'boolean',
            'is_staff_reply' => 'boolean',
            'is_internal_note' => 'boolean',
            'attachments' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (SupportTicketMessage $message): void {
            $message->syncReplyFlags();
        });

        static::saving(function (SupportTicketMessage $message): void {
            $message->syncReplyFlags();
        });
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function scopeAdminReplies(Builder $query): Builder
    {
        if (!self::supportsIsStaffReplyColumn()) {
            return $query->where('is_admin_reply', true);
        }

        return $query->where('is_staff_reply', true);
    }

    public function scopeStaffReplies(Builder $query): Builder
    {
        if (!self::supportsIsStaffReplyColumn()) {
            return $query->where('is_admin_reply', true);
        }

        return $query->where('is_staff_reply', true);
    }

    /**
     * The member-visible thread: everything except staff-only internal notes.
     */
    public function scopeConversation(Builder $query): Builder
    {
        if (!self::supportsIsInternalNoteColumn()) {
            return $query;
        }

        return $query->where('is_internal_note', false);
    }

    public function scopeInternalNotes(Builder $query): Builder
    {
        if (!self::supportsIsInternalNoteColumn()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('is_internal_note', true);
    }

    public function isInternalNote(): bool
    {
        return self::supportsIsInternalNoteColumn() && (bool) $this->is_internal_note;
    }

    public static function supportsInternalNotes(): bool
    {
        return self::supportsIsInternalNoteColumn();
    }

    public function isStaffReply(): bool
    {
        if (self::supportsIsStaffReplyColumn()) {
            return (bool) $this->is_staff_reply;
        }

        return (bool) $this->is_admin_reply;
    }

    public static function replyFlagColumn(): string
    {
        return self::supportsIsStaffReplyColumn() ? 'is_staff_reply' : 'is_admin_reply';
    }

    public static function flushColumnPresenceCache(): void
    {
        self::$hasIsStaffReplyColumn = null;
        self::$hasIsInternalNoteColumn = null;
    }

    private function syncReplyFlags(): void
    {
        if (!self::supportsIsInternalNoteColumn()) {
            unset($this->attributes['is_internal_note']);
        }

        $isStaffReply = $this->is_staff_reply;
        if ($isStaffReply === null) {
            $isStaffReply = (bool) $this->is_admin_reply;
        }

        $this->is_admin_reply = (bool) $isStaffReply;

        if (self::supportsIsStaffReplyColumn()) {
            $this->is_staff_reply = (bool) $isStaffReply;

            return;
        }

        unset($this->attributes['is_staff_reply']);
    }

    private static function supportsIsStaffReplyColumn(): bool
    {
        if (self::$hasIsStaffReplyColumn !== null) {
            return self::$hasIsStaffReplyColumn;
        }

        self::$hasIsStaffReplyColumn = Schema::hasColumn('support_ticket_messages', 'is_staff_reply');

        return self::$hasIsStaffReplyColumn;
    }

    private static function supportsIsInternalNoteColumn(): bool
    {
        if (self::$hasIsInternalNoteColumn !== null) {
            return self::$hasIsInternalNoteColumn;
        }

        self::$hasIsInternalNoteColumn = Schema::hasColumn('support_ticket_messages', 'is_internal_note');

        return self::$hasIsInternalNoteColumn;
    }
}
