<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the member number a new member is created with.
 *
 * A gym that has switched on "Auto-generate member IDs" in General Settings
 * gets its own prefix and a counter that steps up one member at a time.
 * Every other gym keeps the original random number, so numbering only changes
 * for gyms that asked for it.
 */
class MemberNumberGenerator
{
    /** Give up rather than spin forever if the counter has fallen far behind. */
    private const MAX_PROBES = 5000;

    /** How many candidate numbers one lookup checks at a time. */
    private const PROBE_BATCH = 100;

    public function generate(?int $gymId): string
    {
        if ($gymId === null) {
            return $this->random();
        }

        $gym = Gym::query()->find($gymId);

        if (! $gym instanceof Gym) {
            return $this->random();
        }

        $config = GymGeneralSettingsPayload::general($gym)['member_ids'];

        if (! $config['auto_generate']) {
            return $this->random();
        }

        return $this->sequential($gym) ?? $this->random();
    }

    /**
     * The next number in the gym's own sequence. The gym row is locked for the
     * length of the transaction so two members registering at once cannot be
     * handed the same number.
     */
    private function sequential(Gym $gym): ?string
    {
        try {
            return DB::transaction(function () use ($gym): string {
                $locked = Gym::query()->whereKey($gym->getKey())->lockForUpdate()->first() ?? $gym;
                $config = GymGeneralSettingsPayload::general($locked)['member_ids'];

                $prefix = $config['prefix'];
                $number = $this->firstFreeNumber($prefix, max(1, (int) $config['next_number']));

                $settings = is_array($locked->settings) ? $locked->settings : [];
                data_set($settings, 'general.member_ids.next_number', $number + 1);
                $locked->settings = $settings;

                // Quietly: a member registering should not look like the owner
                // edited the gym record.
                $locked->saveQuietly();

                return $prefix.$number;
            });
        } catch (\Throwable $e) {
            Log::warning('Falling back to a random member number.', [
                'gym_id' => $gym->getKey(),
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The first number from $start whose member number nobody holds.
     *
     * users.member_number has one unique index for every gym on the node, and a
     * deleted member keeps their number in it. So the check looks across all
     * gyms and includes deleted members; a per-gym check handed gym B the '1'
     * gym A already had, and the INSERT then failed on the unique index.
     */
    private function firstFreeNumber(string $prefix, int $start): int
    {
        for ($offset = 0; $offset < self::MAX_PROBES; $offset += self::PROBE_BATCH) {
            $candidates = [];
            for ($i = 0; $i < self::PROBE_BATCH; $i++) {
                $candidates[$start + $offset + $i] = $prefix.($start + $offset + $i);
            }

            $taken = User::query()
                ->withoutGlobalScopes()
                ->whereIn('member_number', array_values($candidates))
                ->pluck('member_number')
                // The column compares without case, as the unique index does.
                ->map(fn ($value): string => mb_strtolower((string) $value))
                ->all();
            $taken = array_flip($taken);

            foreach ($candidates as $number => $candidate) {
                if (! isset($taken[mb_strtolower($candidate)])) {
                    return $number;
                }
            }
        }

        throw new RuntimeException('No free member number near the stored counter.');
    }

    private function random(): string
    {
        return 'MEM'.now()->format('ymd').strtoupper(Str::random(4));
    }
}
