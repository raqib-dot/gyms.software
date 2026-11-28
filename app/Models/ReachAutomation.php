<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReachAutomation extends Model
{
    use SoftDeletes;

    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_SMS = 'sms';
    public const CHANNEL_BOTH = 'both';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_DRAFT = 'draft';

    protected $fillable = [
        'name',
        'key',
        'description',
        'channel',
        'trigger_event',
        'email_template_id',
        'sms_template_id',
        'enabled',
        'is_system',
        'is_wired',
        'status',
        'delay_amount',
        'delay_unit',
        'audience_rules',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'is_system' => 'boolean',
            'is_wired' => 'boolean',
            'audience_rules' => 'array',
        ];
    }

    public function emailTemplate(): BelongsTo
    {
        return $this->belongsTo(ReachEmailTemplate::class, 'email_template_id')->withoutGlobalScope('gym');
    }

    public function smsTemplate(): BelongsTo
    {
        return $this->belongsTo(ReachSmsTemplate::class, 'sms_template_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ReachAutomationLog::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return array<int, string>
     */
    public function channelList(): array
    {
        return match ($this->channel) {
            self::CHANNEL_BOTH => [self::CHANNEL_EMAIL, self::CHANNEL_SMS],
            self::CHANNEL_SMS => [self::CHANNEL_SMS],
            default => [self::CHANNEL_EMAIL],
        };
    }
}
