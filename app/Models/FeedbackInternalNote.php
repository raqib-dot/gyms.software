<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeedbackInternalNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'feedback_id',
        'user_id',
        'message',
        'is_visible_to_member',
    ];

    protected function casts(): array
    {
        return [
            'is_visible_to_member' => 'boolean',
        ];
    }

    // Relationships
    public function feedback(): BelongsTo
    {
        return $this->belongsTo(Feedback::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // Alias for author
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // Scopes
    public function scopeVisibleToMember($query)
    {
        return $query->where('is_visible_to_member', true);
    }

    public function scopeInternalOnly($query)
    {
        return $query->where('is_visible_to_member', false);
    }

    public function scopeByUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    // Helper methods
    public function isVisibleToMember(): bool
    {
        return $this->is_visible_to_member;
    }

    public function makeVisibleToMember(): void
    {
        $this->update(['is_visible_to_member' => true]);
    }

    public function makeInternal(): void
    {
        $this->update(['is_visible_to_member' => false]);
    }
}