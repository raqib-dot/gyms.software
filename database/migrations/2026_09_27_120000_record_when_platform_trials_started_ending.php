<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Records when this node started setting £0.99 trials to end after their
 * month. Trials that started before then may have renewed for months, and
 * the webhook leaves those running until support has told the owner. A
 * trial that started later and still renewed was missed by mistake, so it
 * is ended as usual instead of renewing at the trial price for good.
 *
 * PlatformTrialUsage::TRIAL_STOP_STARTED_SETTING names the same key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('settings')) {
            return;
        }

        $key = 'billing.platform_trial_stop_started_at';
        if (DB::table('settings')->where('key', $key)->exists()) {
            return;
        }

        DB::table('settings')->insert([
            'key' => $key,
            'value' => now()->toIso8601String(),
            'type' => 'string',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::forget('setting.'.$key);
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('settings')) {
            return;
        }

        $key = 'billing.platform_trial_stop_started_at';
        DB::table('settings')->where('key', $key)->delete();
        Cache::forget('setting.'.$key);
    }
};
