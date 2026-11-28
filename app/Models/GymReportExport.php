<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per report export a gym runs (CSV or PDF), so the reports page can
 * show what was recently pulled and by whom.
 */
class GymReportExport extends Model
{
    use BelongsToGym;

    protected $fillable = [
        'gym_id',
        'user_id',
        'report_type',
        'format',
        'period_start',
        'period_end',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    /**
     * Kept in the central DB beside gym_report_schedules even in multi_db mode.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
