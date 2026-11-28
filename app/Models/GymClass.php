<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class GymClass extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'uuid',
        'name',
        'slug',
        'description',
        'short_description',
        'category',
        'default_trainer_id',
        'difficulty_level',
        'location',
        'tags',
        'duration_minutes',
        'max_capacity',
        'min_capacity',
        'requires_booking',
        'booking_opens_hours',
        'booking_closes_hours',
        'cancellation_hours',
        'allows_waitlist',
        'waitlist_max',
        'requires_membership',
        'allowed_membership_plans',
        'requires_equipment',
        'required_equipment',
        'allow_drop_in',
        'drop_in_price',
        'currency',
        'image_path',
        'thumbnail_path',
        'video_url',
        'color',
        'is_featured',
        'display_order',
        'is_active',
        'is_visible',
    ];

    protected function casts(): array
    {
        return [
            'allowed_membership_plans' => 'array',
            'required_equipment' => 'array',
            'tags' => 'array',
            'requires_booking' => 'boolean',
            'allows_waitlist' => 'boolean',
            'requires_membership' => 'boolean',
            'requires_equipment' => 'boolean',
            'allow_drop_in' => 'boolean',
            'drop_in_price' => 'decimal:2',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'is_visible' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($class) {
            if (empty($class->uuid)) {
                $class->uuid = (string) Str::uuid();
            }
            if (empty($class->slug)) {
                $class->slug = Str::slug($class->name);
            }
        });

        static::updated(function (GymClass $class) {
            if (!$class->wasChanged('gym_id')) {
                return;
            }

            // gym_id is denormalized onto schedules + bookings for tenant scoping.
            ClassSchedule::withoutGlobalScope('gym')
                ->where('gym_class_id', $class->id)
                ->update(['gym_id' => $class->gym_id]);

            ClassBooking::withoutGlobalScope('gym')
                ->whereIn(
                    'class_schedule_id',
                    ClassSchedule::withoutGlobalScope('gym')
                        ->select('id')
                        ->where('gym_class_id', $class->id)
                )
                ->update(['gym_id' => $class->gym_id]);
        });
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(ClassSchedule::class);
    }

    public function defaultTrainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'default_trainer_id');
    }

    public function upcomingSchedules(): HasMany
    {
        return $this->hasMany(ClassSchedule::class)
                    ->where('starts_at', '>=', now())
                    ->where('status', 'scheduled')
                    ->orderBy('starts_at');
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeVisible($query)
    {
        return $query->where('is_visible', true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeCategory($query, string $category)
    {
        return $query->where('category', $category);
    }

    // Accessors
    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? asset('storage/' . $this->image_path) : null;
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->thumbnail_path ? asset('storage/' . $this->thumbnail_path) : null;
    }

    public function getFormattedDurationAttribute(): string
    {
        if ($this->duration_minutes >= 60) {
            $hours = floor($this->duration_minutes / 60);
            $mins = $this->duration_minutes % 60;
            return $mins > 0 ? "{$hours}h {$mins}m" : "{$hours}h";
        }
        return "{$this->duration_minutes}m";
    }

    public function getFormattedDropInPriceAttribute(): string
    {
        return $this->drop_in_price ? '£' . number_format($this->drop_in_price, 2) : 'N/A';
    }

    // Methods
    public function canUserBook(User $user): bool
    {
        if (!$this->is_active) {
            return false;
        }

        if ($this->requires_membership) {
            $membership = $user->getCurrentMembership();
            if (!$membership || !$membership->canBookClass()) {
                return false;
            }

            // Check if user's plan is allowed
            if ($this->allowed_membership_plans !== null) {
                if (!in_array($membership->membership_plan_id, $this->allowed_membership_plans)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function getBookingWindowStart(): ?\Carbon\Carbon
    {
        return now()->addHours($this->booking_opens_hours);
    }

    public function isBookingOpen(ClassSchedule $schedule): bool
    {
        $opensAt = $schedule->starts_at->copy()->subHours($this->booking_opens_hours);

        // The session-level close (Schedule a Class form) overrides the class type.
        $closesAt = $schedule->booking_closes_minutes !== null
            ? $schedule->starts_at->copy()->subMinutes((int) $schedule->booking_closes_minutes)
            : $schedule->starts_at->copy()->subHours($this->booking_closes_hours);

        return now()->between($opensAt, $closesAt);
    }
}