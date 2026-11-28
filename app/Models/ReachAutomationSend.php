<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReachAutomationSend extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'automation_key',
        'membership_id',
        'user_id',
        'reach_email_template_id',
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
        // Reach is explicitly per-gym; do not automatically broaden to linked-gym datasets.
        return false;
    }
}
