<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class ConversationFolder extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'scope',
        'gym_id',
        'type',
        'color',
        'description',
        'rule',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'rule' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $folder): void {
            if (trim((string) $folder->slug) === '') {
                $folder->slug = Str::slug((string) $folder->name);
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(
            ReachConversation::class,
            'conversation_folder_conversation',
            'folder_id',
            'conversation_id'
        )->withTimestamps();
    }
}
