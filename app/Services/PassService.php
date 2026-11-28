<?php

namespace App\Services;

use App\Models\Pass;
use App\Models\PassUsage;
use App\Models\User;
use App\Exceptions\PassException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PassService
{
    /**
     * Create a new pass for a member.
     */
    public function createPass(
        int $gymId,
        int $userId,
        string $type,
        int $quantity,
        ?float $price = null,
        ?string $label = null,
        ?\DateTimeInterface $expiresAt = null
    ): Pass {
        return Pass::create([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'type' => $type,
            'label' => $label,
            'total_quantity' => $quantity,
            'remaining' => $quantity,
            'price' => $price,
            'purchased_at' => now(),
            'activated_at' => now(),
            'expires_at' => $expiresAt,
            'is_active' => true,
        ]);
    }

    /**
     * Get all active passes for a user.
     */
    public function getActivePasses(int $userId): Collection
    {
        return Pass::where('user_id', $userId)
            ->active()
            ->orderBy('expires_at')
            ->get();
    }

    /**
     * Get passes of a specific type for a user.
     */
    public function getPassesByType(int $userId, string $type): Collection
    {
        return Pass::where('user_id', $userId)
            ->active()
            ->ofType($type)
            ->orderBy('expires_at')
            ->get();
    }

    /**
     * Check if user has any valid pass.
     */
    public function hasValidPass(int $userId): bool
    {
        return Pass::where('user_id', $userId)
            ->active()
            ->exists();
    }

    /**
     * Check if user has a valid pass of specific type.
     */
    public function hasValidPassOfType(int $userId, string $type): bool
    {
        return Pass::where('user_id', $userId)
            ->active()
            ->ofType($type)
            ->exists();
    }

    /**
     * Use a pass for gym entry.
     *
     * @throws PassException
     */
    public function usePassForEntry(int $userId, ?int $checkInId = null): PassUsage
    {
        return DB::transaction(function () use ($userId, $checkInId) {
            // Get best pass to use (closest to expiry first)
            $pass = Pass::where('user_id', $userId)
                ->active()
                ->whereIn('type', ['day', 'multi_day', 'trial'])
                ->orderBy('expires_at')
                ->lockForUpdate()
                ->first();

            if (!$pass) {
                throw new PassException('No valid pass available for gym entry.');
            }

            $usage = $pass->deduct(1, 'gym_entry', $checkInId);

            if (!$usage) {
                throw new PassException('Failed to deduct pass.');
            }

            return $usage;
        });
    }

    /**
     * Use a pass for class attendance.
     *
     * @throws PassException
     */
    public function usePassForClass(int $userId, int $classBookingId): PassUsage
    {
        return DB::transaction(function () use ($userId, $classBookingId) {
            // Get best class pass to use
            $pass = Pass::where('user_id', $userId)
                ->active()
                ->ofType('class')
                ->orderBy('expires_at')
                ->lockForUpdate()
                ->first();

            if (!$pass) {
                throw new PassException('No valid class pass available.');
            }

            $usage = $pass->deduct(1, 'class_attendance', null, $classBookingId);

            if (!$usage) {
                throw new PassException('Failed to deduct class pass.');
            }

            return $usage;
        });
    }

    /**
     * Use a trainer bundle pass.
     *
     * @throws PassException
     */
    public function useTrainerPass(int $userId): PassUsage
    {
        return DB::transaction(function () use ($userId) {
            $pass = Pass::where('user_id', $userId)
                ->active()
                ->ofType('trainer_bundle')
                ->orderBy('expires_at')
                ->lockForUpdate()
                ->first();

            if (!$pass) {
                throw new PassException('No valid trainer pass available.');
            }

            $usage = $pass->deduct(1, 'trainer_session');

            if (!$usage) {
                throw new PassException('Failed to deduct trainer pass.');
            }

            return $usage;
        });
    }

    /**
     * Cancel a pass.
     */
    public function cancelPass(Pass $pass, ?string $reason = null): void
    {
        $pass->update([
            'is_active' => false,
            'notes' => $reason ? ($pass->notes ? "{$pass->notes}\n\nCancelled: {$reason}" : "Cancelled: {$reason}") : $pass->notes,
        ]);
    }

    /**
     * Expire all passes that have passed their expiry date.
     */
    public function expireOldPasses(): int
    {
        return Pass::where('is_active', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['is_active' => false]);
    }

    /**
     * Get pass usage history for a user.
     */
    public function getUsageHistory(int $userId, int $limit = 50): Collection
    {
        return PassUsage::where('user_id', $userId)
            ->with(['pass', 'checkIn', 'classBooking'])
            ->orderBy('used_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get passes expiring soon.
     */
    public function getExpiringPasses(int $gymId, int $days = 7): Collection
    {
        return Pass::where('gym_id', $gymId)
            ->active()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($days))
            ->with('user')
            ->orderBy('expires_at')
            ->get();
    }

    /**
     * Get passes with low remaining quantity.
     */
    public function getLowQuantityPasses(int $gymId, int $threshold = 2): Collection
    {
        return Pass::where('gym_id', $gymId)
            ->active()
            ->where('remaining', '<=', $threshold)
            ->where('remaining', '>', 0)
            ->with('user')
            ->orderBy('remaining')
            ->get();
    }

    /**
     * Get pass statistics for a gym.
     */
    public function getPassStats(int $gymId): array
    {
        $passes = Pass::where('gym_id', $gymId);

        return [
            'total_active' => (clone $passes)->active()->count(),
            'total_expired' => (clone $passes)->expired()->count(),
            'total_exhausted' => (clone $passes)->where('remaining', 0)->count(),
            'by_type' => $passes->active()
                ->selectRaw('type, COUNT(*) as count, SUM(remaining) as total_remaining')
                ->groupBy('type')
                ->pluck('count', 'type')
                ->toArray(),
            'usages_today' => PassUsage::where('gym_id', $gymId)
                ->whereDate('used_at', today())
                ->count(),
            'usages_this_week' => PassUsage::where('gym_id', $gymId)
                ->whereBetween('used_at', [now()->startOfWeek(), now()->endOfWeek()])
                ->count(),
        ];
    }
}