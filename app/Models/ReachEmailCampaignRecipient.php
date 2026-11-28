<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReachEmailCampaignRecipient extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'reach_email_campaign_id',
        'user_id',
        'email',
        'status',
        'sent_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }
}
