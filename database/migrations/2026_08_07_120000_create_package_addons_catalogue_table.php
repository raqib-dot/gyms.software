<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The add-on catalogue that used to live in PackageAddonConfigService::DEFAULTS
     * and AdminPackageAddonController::addonDefinitions(). Seeded here so the six
     * shipped add-ons keep their currently configured Stripe prices.
     *
     * @var array<int, array<string, mixed>>
     */
    private const SYSTEM_ADDONS = [
        [
            'key' => 'extra_kiosk',
            'label' => 'Extra Kiosks',
            'description' => 'Add more kiosk terminal capacity without changing your package.',
            'unit_amount_pence' => 2900,
            'price_suffix' => '/month/kiosk',
            'category' => 'Operations',
            'category_tone' => 'blue',
            'icon' => 'kiosk',
            'grants_feature' => null,
            'eligibility_rule' => 'extra_kiosk',
            'quantity_mode' => 'variable',
            'sort_order' => 10,
        ],
        [
            'key' => 'pos',
            'label' => 'POS Terminal',
            'description' => 'Enable a dedicated point-of-sale terminal for reception and cashier workflows.',
            'unit_amount_pence' => 9900,
            'price_suffix' => '/month',
            'category' => 'Sales',
            'category_tone' => 'purple',
            'icon' => 'pos',
            'grants_feature' => null,
            'eligibility_rule' => 'pos',
            'quantity_mode' => 'fixed',
            'sort_order' => 20,
        ],
        [
            'key' => 'qr_access',
            'label' => 'QR Access',
            'description' => 'Let members check in from QR codes.',
            'unit_amount_pence' => 3900,
            'price_suffix' => '/month',
            'category' => 'Access',
            'category_tone' => 'green',
            'icon' => 'qr',
            'grants_feature' => null,
            'eligibility_rule' => 'access_qr',
            'quantity_mode' => 'fixed',
            'sort_order' => 30,
        ],
        [
            'key' => 'fingerprint_access',
            'label' => 'Fingerprint Access',
            'description' => 'Enable fingerprint check-in for supported terminals.',
            'unit_amount_pence' => 4900,
            'price_suffix' => '/month',
            'category' => 'Access',
            'category_tone' => 'green',
            'icon' => 'fingerprint',
            'grants_feature' => null,
            'eligibility_rule' => 'access_fingerprint',
            'quantity_mode' => 'fixed',
            'sort_order' => 40,
        ],
        [
            'key' => 'rfid_access',
            'label' => 'RFID Access',
            'description' => 'Enable RFID card or fob check-in.',
            'unit_amount_pence' => 4900,
            'price_suffix' => '/month',
            'category' => 'Access',
            'category_tone' => 'green',
            'icon' => 'rfid',
            'grants_feature' => null,
            'eligibility_rule' => 'access_rfid',
            'quantity_mode' => 'fixed',
            'sort_order' => 50,
        ],
        [
            'key' => 'branded_app',
            'label' => 'Branded Android + iOS App',
            'description' => 'A gym-branded mobile app across Android and iOS.',
            'unit_amount_pence' => 14900,
            'price_suffix' => '/month',
            'category' => 'Engagement',
            'category_tone' => 'pink',
            'icon' => 'mobile',
            'grants_feature' => null,
            'eligibility_rule' => 'paid_package',
            'quantity_mode' => 'fixed',
            'sort_order' => 60,
        ],
    ];

    /**
     * @var array<string, mixed>
     */
    private const CUSTOM_WEBSITE_ADDON = [
        'key' => 'custom_website',
        'label' => 'Custom Website',
        'description' => 'A public website for the gym, with membership sign-up and contact enquiries.',
        'unit_amount_pence' => 7900,
        'price_suffix' => '/month',
        'category' => 'Engagement',
        'category_tone' => 'pink',
        'icon' => 'globe',
        'grants_feature' => 'website',
        'eligibility_rule' => 'paid_package',
        'quantity_mode' => 'fixed',
        'sort_order' => 70,
    ];

    public function up(): void
    {
        Schema::create('package_addons', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 80)->unique();
            $table->string('label');
            $table->text('description')->nullable();
            $table->string('stripe_price_id')->nullable();
            $table->unsignedInteger('unit_amount_pence')->default(0);
            $table->char('currency', 3)->default('GBP');
            $table->string('price_suffix', 40)->default('/month');
            $table->string('category', 60)->default('General');
            $table->string('category_tone', 20)->default('blue');
            $table->string('icon', 40)->default('addon');

            // Feature key this add-on unlocks on Gym::hasFeature() when active.
            $table->string('grants_feature', 80)->nullable();

            // Which package eligibility check gates the buy button.
            $table->string('eligibility_rule', 40)->default('paid_package');

            // 'fixed' bills a single unit, 'variable' exposes a quantity stepper.
            $table->string('quantity_mode', 20)->default('fixed');

            $table->boolean('is_active')->default(true);

            // Shipped add-ons with bespoke eligibility logic; cannot be deleted or re-keyed.
            $table->boolean('is_system')->default(false);

            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
            $table->index('grants_feature');
        });

        $now = now();
        $rows = [];

        foreach (self::SYSTEM_ADDONS as $addon) {
            $rows[] = [
                ...$addon,
                'currency' => 'GBP',
                // Carry over whatever the admin node has already configured.
                'stripe_price_id' => $this->settingValue("services.package_addons.{$addon['key']}.stripe_price_id", ''),
                'unit_amount_pence' => (int) ($this->settingValue(
                    "services.package_addons.{$addon['key']}.unit_amount_pence",
                    (string) $addon['unit_amount_pence']
                ) ?: $addon['unit_amount_pence']),
                'is_active' => true,
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $rows[] = [
            ...self::CUSTOM_WEBSITE_ADDON,
            'currency' => 'GBP',
            'stripe_price_id' => $this->settingValue('services.package_addons.custom_website.stripe_price_id', ''),
            'is_active' => true,
            'is_system' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('package_addons')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('package_addons');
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
