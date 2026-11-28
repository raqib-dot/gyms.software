<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailLog extends Model
{
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'gym_id',
        'user_id',
        'sender_email',
        'sender_name',
        'recipient_email',
        'recipient_name',
        'recipient_type',
        'email_type',
        'source_type',
        'source_class',
        'mailer',
        'message_id',
        'email_log_content_id',
        'resent_from_id',
        'subject',
        'status',
        'status_code',
        'error_message',
        'metadata',
        'sent_at',
    ];

    /**
     * The attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * Status constants for type safety.
     */
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_BOUNCED = 'bounced';
    public const STATUS_OPENED = 'opened';

    /**
     * Email type constants for onboarding.
     */
    public const TYPE_GYM_WELCOME = 'gym_welcome';
    public const TYPE_SIGNUP_FORM = 'signup_form';
    public const TYPE_ONBOARDING_REMINDER = 'onboarding_reminder';

    /**
     * Email type for gym staff invitations.
     */
    public const TYPE_STAFF_INVITE = 'staff_invite';
    public const TYPE_TRANSACTIONAL = 'transactional';
    public const TYPE_NOTIFICATION = 'notification';
    public const TYPE_OTP = 'otp';
    public const TYPE_MARKETING = 'marketing';

    /**
     * Source type constants for mail origin tracing.
     */
    public const SOURCE_MAILABLE = 'mailable';
    public const SOURCE_NOTIFICATION = 'notification';
    public const SOURCE_RELAY = 'relay';
    public const SOURCE_RAW = 'raw';

    /**
     * Get the gym this email was sent for.
     */
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * The stored full message, when it was kept (needed to resend).
     */
    public function content(): BelongsTo
    {
        return $this->belongsTo(EmailLogContent::class, 'email_log_content_id');
    }

    /**
     * The log row this email was resent from, when it is a resend.
     */
    public function resentFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'resent_from_id');
    }

    public function canBeResent(): bool
    {
        return $this->email_log_content_id !== null;
    }

    /**
     * Get the user this email was sent to.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to filter by gym.
     */
    public function scopeForGym($query, int $gymId)
    {
        return $query->where('gym_id', $gymId);
    }

    /**
     * Scope to filter by email type.
     */
    public function scopeOfType($query, string $type)
    {
        return $query->where('email_type', $type);
    }

    /**
     * Scope to filter by status.
     */
    public function scopeWithStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Create a log entry for a pending email.
     */
    public static function logPending(
        string $emailType,
        string $recipientEmail,
        string $subject,
        ?int $gymId = null,
        ?int $userId = null,
        ?string $recipientName = null,
        ?array $metadata = null
    ): self {
        return static::create([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'recipient_email' => $recipientEmail,
            'recipient_name' => $recipientName,
            'email_type' => $emailType,
            'subject' => $subject,
            'status' => self::STATUS_PENDING,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Mark the email as sent.
     */
    public function markAsSent(?string $statusCode = null): self
    {
        $this->update([
            'status' => self::STATUS_SENT,
            'status_code' => $statusCode ?? '200',
            'sent_at' => now(),
        ]);

        return $this;
    }

    /**
     * Mark the email as failed.
     */
    public function markAsFailed(string $errorMessage, ?string $statusCode = null): self
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'status_code' => $statusCode ?? '500',
            'error_message' => $errorMessage,
        ]);

        return $this;
    }

    /**
     * Get the status badge class for UI display.
     */
    public function getStatusBadgeClassAttribute(): string
    {
        return match($this->status) {
            self::STATUS_PENDING => 'bg-yellow-100 text-yellow-800',
            self::STATUS_SENT => 'bg-blue-100 text-blue-800',
            self::STATUS_DELIVERED => 'bg-green-100 text-green-800',
            self::STATUS_FAILED => 'bg-red-100 text-red-800',
            self::STATUS_BOUNCED => 'bg-red-100 text-red-800',
            self::STATUS_OPENED => 'bg-green-100 text-green-800',
            default => 'bg-gray-100 text-gray-800',
        };
    }

    /**
     * Get the human-readable status label.
     */
    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            self::STATUS_PENDING => 'Pending',
            self::STATUS_SENT => 'Sent',
            self::STATUS_DELIVERED => 'Delivered',
            self::STATUS_FAILED => 'Failed',
            self::STATUS_BOUNCED => 'Bounced',
            self::STATUS_OPENED => 'Opened',
            default => ucfirst($this->status),
        };
    }
}
