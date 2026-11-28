<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Support\GymReportingCache;
use Carbon\Carbon;

class Feedback extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $table = 'feedback';

    /**
     * Backwards-compat aliases.
     *
     * The UI (Blade templates) and some API clients use `comment`/`anonymous`,
     * while the underlying schema stores the text in `message` and uses
     * `is_anonymous`.
     */
    protected $appends = [
        'comment',
        'anonymous',
    ];

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'type',
        'subject',
        'message',
        'rating',
        'category',
        'class_booking_id',
        'trainer_id',
        'class_schedule_id',
        'is_anonymous',
        'contact_email',
        'contact_phone',
        'contact_name',
        'wants_response',
        'status',
        'priority',
        'response',
        'responded_by',
        'responded_at',
        'resolution_notes',
        'resolved_by',
        'resolved_at',
        'internal_notes',
        'is_public',
        'is_featured',
        'attachments',
    ];

    protected function casts(): array
    {
        return [
            'is_anonymous' => 'boolean',
            'wants_response' => 'boolean',
            'attachments' => 'array',
            'responded_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function getCommentAttribute(): ?string
    {
        // Prefer the canonical schema column.
        // (Some older code paths used `content` so keep a soft fallback.)
        return $this->message ?? $this->getAttribute('content');
    }

    public function setCommentAttribute(?string $value): void
    {
        $this->attributes['message'] = $value;
    }

    public function getAnonymousAttribute(): bool
    {
        return (bool) $this->is_anonymous;
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($feedback) {
            if (empty($feedback->uuid)) {
                $feedback->uuid = (string) Str::uuid();
            }
            if (empty($feedback->status)) {
                $feedback->status = 'new';
            }
            if (empty($feedback->priority)) {
                $feedback->priority = self::calculatePriority($feedback);
            }
        });

        static::created(function (self $model) {
            static::flushRelevantCache($model);
        });

        static::updated(function (self $model) {
            static::flushRelevantCache($model);
        });

        static::deleted(function (self $model) {
            static::flushRelevantCache($model);
        });
    }

    /**
     * Drop this gym's cached dashboard and report figures. On a file or
     * database store this must not flush the whole cache: that also wipes the
     * kiosk PIN lockout counters, login throttles and signup codes. See
     * GymReportingCache.
     */
    protected static function flushRelevantCache(?self $model = null): void
    {
        GymReportingCache::forgetForGym($model?->gym_id, ['feedback', 'dashboard', 'analytics', 'reporting']);
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checkIn(): BelongsTo
    {
        return $this->belongsTo(CheckIn::class);
    }

    public function classBooking(): BelongsTo
    {
        return $this->belongsTo(ClassBooking::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    // Scopes
    public function scopeForGym(Builder $query, int $gymId): Builder
    {
        return $query->where('gym_id', $gymId);
    }

    public function scopeNew(Builder $query): Builder
    {
        return $query->where('status', 'new');
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->where('status', 'in_progress');
    }

    public function scopeResolved(Builder $query): Builder
    {
        return $query->where('status', 'resolved');
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->where('status', 'closed');
    }

    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->whereIn('status', ['new', 'in_progress']);
    }

    public function scopeHighPriority(Builder $query): Builder
    {
        return $query->whereIn('priority', ['high', 'urgent']);
    }

    public function scopeRequiringResponse(Builder $query): Builder
    {
        return $query->where('contact_requested', true)
            ->whereNull('responded_at');
    }

    public function scopeComplaints(Builder $query): Builder
    {
        return $query->where('feedback_type', 'complaint');
    }

    public function scopeSuggestions(Builder $query): Builder
    {
        return $query->where('feedback_type', 'suggestion');
    }

    public function scopeCompliments(Builder $query): Builder
    {
        return $query->where('feedback_type', 'compliment');
    }

    public function scopeByCategory(Builder $query, string $category): Builder
    {
        return $query->where('category', $category);
    }

    public function scopeByRating(Builder $query, int $minRating, ?int $maxRating = null): Builder
    {
        $query->where('rating', '>=', $minRating);
        if ($maxRating) {
            $query->where('rating', '<=', $maxRating);
        }
        return $query;
    }

    public function scopeRecent(Builder $query, int $days = 7): Builder
    {
        return $query->where('created_at', '>=', now()->subDays($days));
    }

    public function scopeFromKiosk(Builder $query): Builder
    {
        return $query->where('source', 'kiosk');
    }

    // Status checks
    public function isNew(): bool
    {
        return $this->status === 'new';
    }

    public function isInProgress(): bool
    {
        return $this->status === 'in_progress';
    }

    public function isResolved(): bool
    {
        return $this->status === 'resolved';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public function needsResponse(): bool
    {
        return $this->contact_requested && !$this->responded_at;
    }

    public function isUrgent(): bool
    {
        return $this->priority === 'urgent';
    }

    // Accessors
    public function getDisplayNameAttribute(): string
    {
        if ($this->is_anonymous) {
            return 'Anonymous';
        }
        return $this->user?->name ?? 'Unknown';
    }

    public function getRatingStarsAttribute(): string
    {
        if (!$this->rating) {
            return '';
        }
        return str_repeat('★', $this->rating) . str_repeat('☆', 5 - $this->rating);
    }

    public function getFeedbackTypeDisplayAttribute(): string
    {
        $types = [
            'complaint' => 'Complaint',
            'suggestion' => 'Suggestion',
            'compliment' => 'Compliment',
            'question' => 'Question',
            'general' => 'General Feedback',
        ];

        return $types[$this->feedback_type] ?? ucfirst($this->feedback_type);
    }

    public function getCategoryDisplayAttribute(): string
    {
        $categories = [
            'facilities' => 'Facilities',
            'equipment' => 'Equipment',
            'cleanliness' => 'Cleanliness',
            'staff' => 'Staff',
            'classes' => 'Classes',
            'membership' => 'Membership',
            'billing' => 'Billing',
            'app' => 'App/Technology',
            'other' => 'Other',
        ];

        return $categories[$this->category] ?? ucfirst($this->category);
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match($this->status) {
            'new' => 'badge-info',
            'in_progress' => 'badge-warning',
            'resolved' => 'badge-success',
            'closed' => 'badge-default',
            default => 'badge-default',
        };
    }

    public function getPriorityBadgeClassAttribute(): string
    {
        return match($this->priority) {
            'urgent' => 'badge-danger',
            'high' => 'badge-warning',
            'medium' => 'badge-info',
            'low' => 'badge-default',
            default => 'badge-default',
        };
    }

    public function getTimeToResolveAttribute(): ?string
    {
        if (!$this->resolved_at) {
            return null;
        }

        $diff = $this->created_at->diff($this->resolved_at);
        
        if ($diff->days > 0) {
            return $diff->days . ' day' . ($diff->days > 1 ? 's' : '');
        }
        if ($diff->h > 0) {
            return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '');
        }
        return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '');
    }

    // Actions
    public function assignTo(User $staff): void
    {
        $this->update([
            'assigned_to' => $staff->id,
            'status' => $this->isNew() ? 'in_progress' : $this->status,
        ]);
    }

    public function respond(string $response, User $responder): void
    {
        $this->update([
            'response' => $response,
            'responded_by' => $responder->id,
            'responded_at' => now(),
        ]);
    }

    public function resolve(?string $resolution = null): void
    {
        $data = [
            'status' => 'resolved',
            'resolved_at' => now(),
        ];

        if ($resolution) {
            $data['response'] = $this->response 
                ? $this->response . "\n\nResolution: " . $resolution
                : $resolution;
        }

        $this->update($data);
    }

    public function close(): void
    {
        $this->update([
            'status' => 'closed',
            'resolved_at' => $this->resolved_at ?? now(),
        ]);
    }

    public function reopen(): void
    {
        $this->update([
            'status' => 'in_progress',
            'resolved_at' => null,
        ]);
    }

    public function escalate(): void
    {
        $this->update([
            'priority' => 'urgent',
        ]);
    }

    public function addTags(array $newTags): void
    {
        $existingTags = $this->tags ?? [];
        $this->update([
            'tags' => array_unique(array_merge($existingTags, $newTags)),
        ]);
    }

    // Factory methods
    public static function createFromKiosk(
        int $gymId,
        ?int $userId,
        ?int $checkInId,
        array $data
    ): self {
        return self::create([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'check_in_id' => $checkInId,
            'feedback_type' => $data['type'] ?? 'general',
            'category' => $data['category'] ?? 'general',
            'rating' => $data['rating'] ?? null,
            'title' => $data['title'] ?? null,
            'content' => $data['content'],
            'is_anonymous' => $data['anonymous'] ?? false,
            'contact_requested' => $data['contact_requested'] ?? false,
            'contact_email' => $data['contact_email'] ?? null,
            'source' => 'kiosk',
            'device_info' => $data['device_info'] ?? null,
        ]);
    }

    public static function createFromApp(
        int $gymId,
        int $userId,
        array $data
    ): self {
        return self::create([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'class_booking_id' => $data['class_booking_id'] ?? null,
            'transaction_id' => $data['transaction_id'] ?? null,
            'feedback_type' => $data['type'] ?? 'general',
            'category' => $data['category'] ?? 'general',
            'rating' => $data['rating'] ?? null,
            'title' => $data['title'] ?? null,
            'content' => $data['content'],
            'is_anonymous' => false,
            'contact_requested' => $data['contact_requested'] ?? false,
            'source' => 'app',
        ]);
    }

    // Helper methods
    protected static function calculatePriority(self $feedback): string
    {
        // Complaints are higher priority
        if ($feedback->feedback_type === 'complaint') {
            return $feedback->rating && $feedback->rating <= 2 ? 'high' : 'medium';
        }

        // Low ratings need attention
        if ($feedback->rating && $feedback->rating <= 2) {
            return 'medium';
        }

        // Contact requested bumps priority
        if ($feedback->contact_requested) {
            return 'medium';
        }

        return 'low';
    }

    // Reporting helpers
    public static function averageRatingForGym(int $gymId, ?string $category = null): ?float
    {
        $query = self::forGym($gymId)->whereNotNull('rating');
        
        if ($category) {
            $query->byCategory($category);
        }

        return $query->avg('rating');
    }

    public static function countByTypeForGym(int $gymId, ?Carbon $from = null): array
    {
        $query = self::forGym($gymId);
        
        if ($from) {
            $query->where('created_at', '>=', $from);
        }

        return $query->selectRaw('feedback_type, COUNT(*) as count')
            ->groupBy('feedback_type')
            ->pluck('count', 'feedback_type')
            ->toArray();
    }

    public static function unresolvedCountForGym(int $gymId): int
    {
        return self::forGym($gymId)->unresolved()->count();
    }

    public static function averageResolutionTimeForGym(int $gymId): ?float
    {
        $resolved = self::forGym($gymId)
            ->resolved()
            ->whereNotNull('resolved_at')
            ->selectRaw('AVG(TIMESTAMPDIFF(HOUR, created_at, resolved_at)) as avg_hours')
            ->first();

        return $resolved?->avg_hours;
    }

    public static function npsScoreForGym(int $gymId, ?Carbon $from = null): ?float
    {
        $query = self::forGym($gymId)->whereNotNull('rating');
        
        if ($from) {
            $query->where('created_at', '>=', $from);
        }

        $total = $query->count();
        if ($total === 0) {
            return null;
        }

        $promoters = (clone $query)->where('rating', '>=', 4)->count();
        $detractors = (clone $query)->where('rating', '<=', 2)->count();

        return (($promoters - $detractors) / $total) * 100;
    }
}