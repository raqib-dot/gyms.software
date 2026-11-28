<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ReachSmsTemplate extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'name',
        'body',
        'created_by_user_id',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $template): void {
            if (empty($template->uuid)) {
                $template->uuid = (string) Str::uuid();
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
