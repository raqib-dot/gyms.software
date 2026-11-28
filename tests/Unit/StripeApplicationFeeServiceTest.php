<?php

namespace Tests\Unit;

use App\Services\StripeApplicationFeeService;
use Tests\TestCase;

class StripeApplicationFeeServiceTest extends TestCase
{
    private function fees(
        float $percent = 0,
        int $fixedMinor = 0,
        int $maxMinor = 0,
        bool $enabled = true,
        bool $ownAccounts = false
    ): StripeApplicationFeeService {
        config()->set('services.stripe_accounts.application_fee_enabled', $enabled);
        config()->set('services.stripe_accounts.application_fee_percent', $percent);
        config()->set('services.stripe_accounts.application_fee_fixed_minor', $fixedMinor);
        config()->set('services.stripe_accounts.application_fee_max_minor', $maxMinor);
        config()->set('services.stripe_accounts.application_fee_own_accounts', $ownAccounts);

        return new StripeApplicationFeeService();
    }

    public function test_it_takes_nothing_until_a_fee_is_configured(): void
    {
        $fees = $this->fees();

        $this->assertFalse($fees->isEnabled());
        $this->assertNull($fees->feeMinorForAmount(50.00, 'GBP'));
        $this->assertNull($fees->feePercent());
    }

    public function test_a_switched_off_fee_takes_nothing_even_with_amounts_set(): void
    {
        $fees = $this->fees(percent: 2.5, fixedMinor: 20, enabled: false);

        $this->assertFalse($fees->isEnabled());
        $this->assertFalse($fees->appliesToAccount(platformManaged: true));
        $this->assertFalse($fees->appliesToAccount(platformManaged: false));
    }

    public function test_settings_saved_as_strings_still_switch_the_fee_on(): void
    {
        // Settings come back from the database as strings, not booleans.
        config()->set('services.stripe_accounts.application_fee_enabled', '1');
        config()->set('services.stripe_accounts.application_fee_percent', '2.5');
        config()->set('services.stripe_accounts.application_fee_fixed_minor', '0');
        config()->set('services.stripe_accounts.application_fee_max_minor', '0');
        config()->set('services.stripe_accounts.application_fee_own_accounts', '0');

        $fees = new StripeApplicationFeeService();

        $this->assertTrue($fees->isEnabled());
        $this->assertFalse($fees->chargesOwnAccounts());
        $this->assertSame(100, $fees->feeMinorForAmount(40.00, 'GBP'));
    }

    public function test_only_platform_created_accounts_pay_by_default(): void
    {
        $fees = $this->fees(percent: 2.5);

        $this->assertTrue($fees->appliesToAccount(platformManaged: true));
        $this->assertFalse($fees->appliesToAccount(platformManaged: false));
    }

    public function test_gyms_own_accounts_pay_when_the_admin_says_so(): void
    {
        $fees = $this->fees(percent: 2.5, ownAccounts: true);

        $this->assertTrue($fees->chargesOwnAccounts());
        $this->assertTrue($fees->appliesToAccount(platformManaged: true));
        $this->assertTrue($fees->appliesToAccount(platformManaged: false));
    }

    public function test_it_takes_a_percentage_of_the_charge(): void
    {
        $fees = $this->fees(percent: 2.5);

        $this->assertTrue($fees->isEnabled());
        // £40.00 is 4000p; 2.5% of that is 100p.
        $this->assertSame(100, $fees->feeMinorForAmount(40.00, 'GBP'));
        $this->assertSame(2.5, $fees->feePercent());
    }

    public function test_it_adds_the_flat_part_to_the_percentage(): void
    {
        $fees = $this->fees(percent: 2.0, fixedMinor: 30);

        // 2% of 4000p is 80p, plus 30p flat.
        $this->assertSame(110, $fees->feeMinorForAmount(40.00, 'GBP'));
    }

    public function test_the_cap_wins_when_the_fee_would_exceed_it(): void
    {
        $fees = $this->fees(percent: 5.0, maxMinor: 150);

        // 5% of 10000p would be 500p.
        $this->assertSame(150, $fees->feeMinorForAmount(100.00, 'GBP'));
    }

    public function test_it_never_takes_more_than_half_the_payment(): void
    {
        $fees = $this->fees(percent: 40.0, fixedMinor: 500);

        // 40% of 1000p is 400p, plus 500p flat, is 900p — more than the
        // payment is worth keeping. Half of 1000p is the ceiling.
        $this->assertSame(500, $fees->feeMinorForAmount(10.00, 'GBP'));
    }

    public function test_the_configured_percentage_is_itself_clamped_to_half(): void
    {
        $fees = $this->fees(percent: 90.0);

        $this->assertSame(50.0, $fees->feePercent());
    }

    public function test_zero_decimal_currencies_are_not_multiplied_by_a_hundred(): void
    {
        $fees = $this->fees(percent: 10.0);

        // ¥5000 is 5000 minor units, not 500000. A tenth of it is 500.
        $this->assertSame(500, $fees->feeMinorForAmount(5000.00, 'JPY'));
        $this->assertSame(5000, $fees->minorUnits(5000.00, 'JPY'));
        $this->assertSame(500000, $fees->minorUnits(5000.00, 'GBP'));
    }

    public function test_a_fee_that_rounds_away_to_nothing_is_not_charged(): void
    {
        $fees = $this->fees(percent: 0.1);

        // 0.1% of 100p is a tenth of a penny. Stripe rejects a zero fee.
        $this->assertNull($fees->feeMinorForAmount(1.00, 'GBP'));
    }

    public function test_a_free_charge_carries_no_fee(): void
    {
        $fees = $this->fees(percent: 5.0, fixedMinor: 50);

        $this->assertNull($fees->feeMinorForAmount(0.0, 'GBP'));
        $this->assertSame(0, $fees->minorUnits(0.0, 'GBP'));
    }

    public function test_current_settings_describe_what_the_admin_page_shows(): void
    {
        $fees = $this->fees(percent: 1.5, fixedMinor: 20, maxMinor: 300, ownAccounts: true);

        $this->assertSame([
            'enabled' => true,
            'percent' => 1.5,
            'fixedMinor' => 20,
            'maxMinor' => 300,
            'ownAccounts' => true,
        ], $fees->currentSettings());
    }

    public function test_settings_for_storage_are_strings_clamped_to_what_a_charge_can_carry(): void
    {
        $fees = $this->fees();

        $this->assertSame([
            StripeApplicationFeeService::SETTING_ENABLED => '1',
            StripeApplicationFeeService::SETTING_PERCENT => '50',
            StripeApplicationFeeService::SETTING_FIXED_MINOR => '0',
            StripeApplicationFeeService::SETTING_MAX_MINOR => '250',
            StripeApplicationFeeService::SETTING_OWN_ACCOUNTS => '0',
        ], $fees->settingsForStorage(true, 90.0, -5, 250, false));
    }

    public function test_a_payload_from_another_node_only_carries_the_keys_it_names(): void
    {
        $settings = StripeApplicationFeeService::settingsFromPayload([
            StripeApplicationFeeService::SETTING_ENABLED => 'true',
            StripeApplicationFeeService::SETTING_PERCENT => ' 2.5 ',
            StripeApplicationFeeService::SETTING_FIXED_MINOR => '30',
            'services.stripe_connect.enabled' => '1',
        ]);

        $this->assertSame([
            StripeApplicationFeeService::SETTING_ENABLED => '1',
            StripeApplicationFeeService::SETTING_PERCENT => '2.5',
            StripeApplicationFeeService::SETTING_FIXED_MINOR => '30',
        ], $settings);

        $this->assertSame([], StripeApplicationFeeService::settingsFromPayload([
            'services.stripe_connect.enabled' => '1',
        ]));
    }
}
