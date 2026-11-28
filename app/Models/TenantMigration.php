<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantMigration extends Model
{
    protected $fillable = [
        'gym_id',
        'from_node_id',
        'to_node_id',
        'status',
        'started_at',
        'finished_at',
        'error_message',
        'metadata',
        'migration_log',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'metadata' => 'array',
            'migration_log' => 'array',
        ];
    }

    // ==================
    // RELATIONSHIPS
    // ==================

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function fromNode(): BelongsTo
    {
        return $this->belongsTo(ServerNode::class, 'from_node_id');
    }

    public function toNode(): BelongsTo
    {
        return $this->belongsTo(ServerNode::class, 'to_node_id');
    }

    // ==================
    // SCOPES
    // ==================

    public function scopeInProgress($query)
    {
        return $query->whereNotIn('status', ['completed', 'failed']);
    }

    public function scopeFailed($query)
    {
        return $query->whereIn('status', ['failed', 'cleanup_failed']);
    }

    // ==================
    // METHODS
    // ==================

    public function markStatus(string $status, ?string $error = null): void
    {
        $data = ['status' => $status];

        if ($status === 'exporting' && $this->started_at === null) {
            $data['started_at'] = now();
        }

        if (in_array($status, ['completed', 'failed', 'cleanup_failed'], true)) {
            $data['finished_at'] = now();
        }

        if ($error !== null) {
            $data['error_message'] = $error;
        }

        $this->update($data);
    }

    /**
     * Whether the admin page offers Resume for this move. A move Resume closed
     * because the gym's host had changed is not offered again: restarting it
     * would copy the gym over the target. A new move goes through the Migrate
     * form instead, and TenantMigrationService::resume() refuses it as well.
     */
    public function canResume(): bool
    {
        if (!in_array((string) $this->status, ['failed', 'cleanup_failed'], true)) {
            return false;
        }

        $metadata = is_array($this->metadata) ? $this->metadata : [];

        return ($metadata['closed_after_host_change'] ?? false) !== true;
    }

    public function fail(string $message): void
    {
        $this->addLogEntry('failed', $message);
        $this->markStatus('failed', $message);
    }

    /**
     * Append a structured entry to the migration_log.
     *
     * Each entry records: timestamp, step name, message/detail, and optional
     * context data (row counts, sizes, durations, table lists, etc.).
     *
     * Gracefully handles the case where the migration_log column hasn't been
     * added yet (e.g. during deployment before running migrations).
     */
    public function addLogEntry(string $step, string $message, array $context = []): void
    {
        $log = $this->migration_log ?? [];

        $entry = [
            'timestamp' => now()->toIso8601String(),
            'step' => $step,
            'message' => $message,
        ];

        if ($context !== []) {
            $entry['context'] = $context;
        }

        $log[] = $entry;

        try {
            $this->update(['migration_log' => $log]);
        } catch (\Throwable) {
            // Column may not exist yet if the migration hasn't been run.
            // Fall back to storing in metadata.
            $meta = $this->metadata ?? [];
            $meta = is_array($meta) ? $meta : [];
            $meta['migration_log'] = $log;
            $this->update(['metadata' => $meta]);
        }
    }
}
