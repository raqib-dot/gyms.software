<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Services\EmailPackageAllowanceSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sends the email-package allowance of many gyms to their nodes, so an admin
 * editing a package used by lots of gyms does not wait for every node in the
 * request. A node that does not answer gets it from the cluster retry queue.
 */
class PushEmailPackageAllowancesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * @param  array<int, int>  $gymIds
     */
    public function __construct(public readonly array $gymIds) {}

    public function handle(EmailPackageAllowanceSyncService $allowances): void
    {
        foreach (array_chunk(array_values(array_unique($this->gymIds)), 100) as $chunk) {
            foreach (Gym::query()->with('serverNode')->whereKey($chunk)->get() as $gym) {
                $result = $allowances->pushForGym($gym);

                if ($result['status'] === EmailPackageAllowanceSyncService::STATUS_FAILED) {
                    Log::warning('Email package allowance did not reach the gym\'s node', [
                        'gym_id' => $gym->id,
                        'node' => $result['node'] ?? null,
                        'message' => $result['message'] ?? null,
                    ]);
                }
            }
        }
    }
}
