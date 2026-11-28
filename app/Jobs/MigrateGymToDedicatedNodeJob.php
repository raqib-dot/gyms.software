<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\TenantMigrationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Moves a gym onto the node that was launched for it, once that launch has
 * finished. The migration itself then queues the "your server is ready" email
 * (see GymNodeReadyNotifier).
 *
 * A gym whose owner has not finished onboarding is left where it is with the
 * node recorded as its pending target; onboarding's finish step moves it.
 */
class MigrateGymToDedicatedNodeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /**
     * @var array<int, int>
     */
    public array $backoff = [120, 300, 900];

    public int $timeout = 1800;

    public function __construct(public readonly int $gymId, public readonly int $nodeId)
    {
        $this->onQueue('launches');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('gym-dedicated-migration:'.$this->gymId))->expireAfter(1800)->releaseAfter(60),
        ];
    }

    public function handle(TenantMigrationService $migration): void
    {
        $gym = Gym::query()->withoutGlobalScopes()->find($this->gymId);
        $node = ServerNode::query()->find($this->nodeId);
        if (! $gym || ! $node) {
            return;
        }

        if ((int) $gym->server_node_id === (int) $node->id) {
            return;
        }

        if ($gym->server_node_id !== null) {
            Log::warning('Gym is on another node; not moving it to its dedicated node automatically.', [
                'gym_id' => $gym->id,
                'current_node_id' => $gym->server_node_id,
                'dedicated_node_id' => $node->id,
            ]);

            return;
        }

        if ($this->ownerStillOnboarding($gym)) {
            $gym->update(['pending_server_node_id' => $node->id]);

            return;
        }

        if (! $node->fresh()->can_accept_tenants) {
            $this->recordStatus($gym, 'waiting', 'Node '.$node->name.' is not accepting tenants yet.');
            $this->release($this->backoff[$this->attempts() - 1] ?? 900);

            return;
        }

        $result = $migration->migrate($gym, $node);

        if (! ($result['success'] ?? false)) {
            $message = (string) ($result['message'] ?? 'unknown error');
            $this->recordStatus($gym, 'failed', $message);
            Log::error('Automatic move to the dedicated node failed.', [
                'gym_id' => $gym->id,
                'node_id' => $node->id,
                'message' => $message,
                'attempt' => $this->attempts(),
            ]);

            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 900);
            }

            return;
        }

        $gym->refresh();
        $gym->update(['pending_server_node_id' => null]);
        $this->recordStatus($gym->fresh(), 'migrated', 'Moved to '.$node->name.'.');
    }

    private function ownerStillOnboarding(Gym $gym): bool
    {
        $owner = User::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner')
            ->orderBy('id')
            ->first();

        return $owner !== null && $owner->onboarding_completed_at === null;
    }

    private function recordStatus(Gym $gym, string $status, string $message): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'server.migration.status', $status);
        data_set($settings, 'server.migration.message', $message);
        data_set($settings, 'server.migration.updated_at', now()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();
    }
}
