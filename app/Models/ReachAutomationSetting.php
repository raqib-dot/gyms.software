<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReachAutomationSetting extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'automation_key',
        'enabled',
        'reach_email_template_id',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }
}
