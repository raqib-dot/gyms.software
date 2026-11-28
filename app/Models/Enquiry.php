<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * An enquiry sent through the public gyms.software contact form.
 *
 * The sender has no account and no gym on the platform, so everything we know
 * about them lives on this row. Software admins work the queue from
 * Admin -> Enquiries and every reply is emailed back to the address below.
 */
class Enquiry extends Model
{
    protected $table = 'enquiries';

    public const STATUS_NEW = 'new';
    public const STATUS_OPEN = 'open';
    public const STATUS_ANSWERED = 'answered';
    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_NEW,
        self::STATUS_OPEN,
        self::STATUS_ANSWERED,
        self::STATUS_CLOSED,
    ];

    public const PRIORITY_LOW = 'low';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_URGENT = 'urgent';

    public const PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_NORMAL,
        self::PRIORITY_HIGH,
        self::PRIORITY_URGENT,
    ];

    public const TOPIC_SALES = 'sales';
    public const TOPIC_PRODUCT_SUPPORT = 'product_support';
    public const TOPIC_PARTNERSHIPS = 'partnerships';
    public const TOPIC_GENERAL = 'general';

    /**
     * Set by the homepage "Notify me when registration is open" form. Nobody
     * picks it from the Subject select.
     */
    public const TOPIC_REGISTRATION_WAITLIST = 'registration_waitlist';

    /**
     * What the Subject select on /contact offers. These match the four enquiry
     * types the page lists beside the form.
     */
    public const TOPICS = [
        self::TOPIC_SALES,
        self::TOPIC_PRODUCT_SUPPORT,
        self::TOPIC_PARTNERSHIPS,
        self::TOPIC_GENERAL,
    ];

    /**
     * Every topic a new enquiry can carry, which is what the admin queue
     * filters by: the contact form's subjects plus the registration waitlist.
     */
    public const QUEUE_TOPICS = [
        self::TOPIC_SALES,
        self::TOPIC_PRODUCT_SUPPORT,
        self::TOPIC_PARTNERSHIPS,
        self::TOPIC_GENERAL,
        self::TOPIC_REGISTRATION_WAITLIST,
    ];

    /**
     * Superseded topic values. Rows created before the contact page was
     * redesigned still carry these, so topicLabel() keeps naming them even
     * though the form no longer offers them.
     */
    public const LEGACY_TOPICS = [
        'sales_demo',
        'customer_support',
        'hardware_kiosks',
        'other',
    ];

    protected $fillable = [
        'uuid',
        'full_name',
        'email',
        'gym_name',
        'phone',
        'topic',
        'subject',
        'status',
        'priority',
        'assigned_user_id',
        'transactional_consent',
        'marketing_consent',
        'locale',
        'source_url',
        'ip_address',
        'user_agent',
        'first_replied_at',
        'awaiting_reply_at',
        'last_reply_at',
        'closed_at',
        'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'assigned_user_id' => 'integer',
            'transactional_consent' => 'boolean',
            'marketing_consent' => 'boolean',
            'first_replied_at' => 'datetime',
            'awaiting_reply_at' => 'datetime',
            'last_reply_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Enquiry $enquiry): void {
            if (empty($enquiry->uuid)) {
                $enquiry->uuid = (string) Str::uuid();
            }

            if (empty($enquiry->status)) {
                $enquiry->status = self::STATUS_NEW;
            }

            if (empty($enquiry->priority)) {
                $enquiry->priority = self::PRIORITY_NORMAL;
            }

            if (empty($enquiry->topic)) {
                $enquiry->topic = self::TOPIC_GENERAL;
            }

            if (empty($enquiry->subject)) {
                $enquiry->subject = self::topicLabel($enquiry->topic);
            }
        });
    }

    public function messages(): HasMany
    {
        return $this->hasMany(EnquiryMessage::class)->orderBy('created_at');
    }

    /**
     * The newest message the sender would recognise. Internal notes are staff
     * only, so they never become the preview line in the queue.
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(EnquiryMessage::class)
            ->ofMany(['created_at' => 'max', 'id' => 'max'], fn ($query) => $query->conversation());
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id')->withTrashed();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    public function scopeUnhandled(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_NEW);
    }

    /**
     * The enquirer has written and nobody has answered them yet. This is what
     * the sidebar badge counts, so a reply to one of our emails puts the
     * enquiry back in front of the team.
     */
    public function scopeAwaitingReply(Builder $query): Builder
    {
        return $query->whereNotNull('awaiting_reply_at');
    }

    public function isAwaitingReply(): bool
    {
        return $this->awaiting_reply_at !== null;
    }

    public function scopeStillOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_NEW, self::STATUS_OPEN]);
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function reference(): string
    {
        return 'ENQ-' . str_pad((string) $this->getKey(), 5, '0', STR_PAD_LEFT);
    }

    public static function topicLabel(?string $topic): string
    {
        return match ((string) $topic) {
            self::TOPIC_SALES => 'Sales enquiry',
            self::TOPIC_PRODUCT_SUPPORT => 'Product support',
            self::TOPIC_PARTNERSHIPS => 'Partnerships',
            self::TOPIC_GENERAL => 'General enquiry',
            self::TOPIC_REGISTRATION_WAITLIST => 'Registration waitlist',
            // Superseded values, kept so older rows still read correctly.
            'sales_demo' => 'Sales enquiry',
            'customer_support' => 'Product support',
            'hardware_kiosks' => 'Hardware and kiosks',
            'other' => 'General enquiry',
            default => 'General enquiry',
        };
    }

    public static function statusLabel(?string $status): string
    {
        return match ((string) $status) {
            self::STATUS_NEW => 'New',
            self::STATUS_OPEN => 'Open',
            self::STATUS_ANSWERED => 'Answered',
            self::STATUS_CLOSED => 'Closed',
            default => Str::headline((string) $status),
        };
    }

    public static function statusTone(?string $status): string
    {
        return match ((string) $status) {
            self::STATUS_NEW => 'blue',
            self::STATUS_OPEN => 'orange',
            self::STATUS_ANSWERED => 'green',
            self::STATUS_CLOSED => 'slate',
            default => 'slate',
        };
    }

    public static function priorityLabel(?string $priority): string
    {
        return match ((string) $priority) {
            self::PRIORITY_URGENT => 'Urgent',
            self::PRIORITY_HIGH => 'High',
            self::PRIORITY_NORMAL => 'Normal',
            self::PRIORITY_LOW => 'Low',
            default => Str::headline((string) $priority),
        };
    }

    public static function priorityTone(?string $priority): string
    {
        return match ((string) $priority) {
            self::PRIORITY_URGENT, self::PRIORITY_HIGH => 'red',
            self::PRIORITY_NORMAL => 'orange',
            self::PRIORITY_LOW => 'green',
            default => 'slate',
        };
    }
}
