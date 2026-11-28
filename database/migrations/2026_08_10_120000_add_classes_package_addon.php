<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sell classes as a catalogue add-on, mirroring the Custom Website add-on.
     * Gyms whose package lacks classes can buy it; the add-on caps usage at
     * 10 trainer accounts and 35 classes (enforced in code, see
     * PackageAddonConfigService::CLASSES_ADDON_MAX_*).
     *
     * @var array<string, mixed>
     */
    private const CLASSES_ADDON = [
        'key' => 'classes',
        'label' => 'Classes',
        'description' => 'Run classes with schedules, trainer accounts and member bookings. Includes up to 35 classes and 10 trainers.',
        'unit_amount_pence' => 4900,
        'price_suffix' => '/month',
        'category' => 'Operations',
        'category_tone' => 'blue',
        'icon' => 'addon',
        'grants_feature' => 'classes',
        'eligibility_rule' => 'paid_package',
        'quantity_mode' => 'fixed',
        'sort_order' => 80,
    ];

    public function up(): void
    {
        if (! Schema::hasTable('package_addons')) {
            return;
        }

        // A client node may already have mirrored the row from the admin node.
        if (DB::table('package_addons')->where('key', self::CLASSES_ADDON['key'])->exists()) {
            return;
        }

        $now = now();

        DB::table('package_addons')->insert([
            ...self::CLASSES_ADDON,
            'currency' => 'GBP',
            'stripe_price_id' => $this->settingValue('services.package_addons.classes.stripe_price_id', ''),
            'is_active' => true,
            'is_system' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('package_addons')) {
            return;
        }

        DB::table('package_addons')->where('key', self::CLASSES_ADDON['key'])->delete();
    }

    /**
     * Read a settings row directly; Setting::get caches misses and this runs
     * before the app container is necessarily usable for tenant-aware reads.
     */
    private function settingValue(string $key, string $fallback): string
    {
        try {
            if (! Schema::hasTable('settings')) {
                return $fallback;
            }

            $value = DB::table('settings')->where('key', $key)->value('value');
        } catch (\Throwable) {
            return $fallback;
        }

        $value = trim((string) ($value ?? ''));

        return $value !== '' ? $value : $fallback;
    }
};
