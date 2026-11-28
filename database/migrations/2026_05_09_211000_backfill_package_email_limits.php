<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * @var array<string, int>
     */
    private array $monthlyLimitsByCode = [
        'basic' => 500,
        'starter' => 1000,
        'growth' => 3000,
        'scale' => 5500,
        'business' => 15000,
        'pro' => 30000,
    ];

    public function up(): void
    {
        foreach (DB::table('gym_packages')->select(['id', 'code', 'limits'])->get() as $package) {
            $code = strtolower(trim((string) $package->code));
            if (! array_key_exists($code, $this->monthlyLimitsByCode)) {
                continue;
            }

            $limits = json_decode((string) ($package->limits ?? ''), true);
            $limits = is_array($limits) ? $limits : [];
            $limit = $this->monthlyLimitsByCode[$code];

            $limits['monthly_email_limit'] ??= $limit;
            $limits['email_sends_monthly'] ??= $limits['monthly_email_limit'];

            DB::table('gym_packages')
                ->where('id', $package->id)
                ->update([
                    'limits' => json_encode($limits),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('gym_packages')->select(['id', 'limits'])->get() as $package) {
            $limits = json_decode((string) ($package->limits ?? ''), true);
            if (! is_array($limits)) {
                continue;
            }

            unset(
                $limits['monthly_email_limit'],
                $limits['email_sends_monthly']
            );

            DB::table('gym_packages')
                ->where('id', $package->id)
                ->update([
                    'limits' => json_encode($limits),
                    'updated_at' => now(),
                ]);
        }
    }
};
