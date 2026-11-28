<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in an enquiry thread.
 *
 * Three kinds live here: the visitor's opening message (user_id null,
 * is_staff_reply false), a staff reply that was emailed back to them, and a
 * staff-only internal note that the sender never sees.
 */
class EnquiryMessage extends Model
{
    protected $table = 'enquiry_messages';

    protected $fillable = [
        'enquiry_id',
        'user_id',
        'body',
        'is_staff_reply',
        'is_internal_note',
    ];

    protected function casts(): array
    {
        return [
            'enquiry_id' => 'integer',
            'user_id' => 'integer',
            'is_staff_reply' => 'boolean',
            'is_internal_note' => 'boolean',
        ];
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * Everything the sender is allowed to see.
     */
    public function scopeConversation(Builder $query): Builder
    {
        return $query->where('is_internal_note', false);
    }

    public function scopeInternalNotes(Builder $query): Builder
    {
        return $query->where('is_internal_note', true);
    }

    public function scopeStaffReplies(Builder $query): Builder
    {
        return $query->where('is_staff_reply', true)->where('is_internal_note', false);
    }

    public function isInternalNote(): bool
    {
        return (bool) $this->is_internal_note;
    }

    public function isStaffReply(): bool
    {
        return (bool) $this->is_staff_reply;
    }
}
