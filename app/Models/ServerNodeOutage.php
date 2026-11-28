<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServerNodeOutage extends Model
{
    use HasFactory;

    protected $fillable = [
        'server_node_id',
        'started_at',
        'last_alert_sent_at',
        'resolved_at',
        'active',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_alert_sent_at' => 'datetime',
            'resolved_at' => 'datetime',
            'active' => 'boolean',
            'context' => 'array',
        ];
    }

    public function serverNode(): BelongsTo
    {
        return $this->belongsTo(ServerNode::class);
    }
}
