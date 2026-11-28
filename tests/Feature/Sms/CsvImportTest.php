<?php

namespace Tests\Feature\Sms;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_command_uses_highest_price_per_iso_and_skips_blank_iso_rows(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'sms-pricing-');
        file_put_contents($file, implode(PHP_EOL, [
            'ISO,Country,Description,Price / msg',
            'GB,United Kingdom,Carrier A,0.041',
            'GB,United Kingdom,Carrier B,0.052',
            'US,United States,Default,0.015',
            ',Unknown,SATELLITE,0.500',
        ]));

        $exitCode = Artisan::call('sms:import-pricing', [
            'file' => $file,
        ]);

        $this->assertSame(0, $exitCode);

        $this->assertDatabaseHas('sms_destination_rates', [
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.052000',
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('sms_destination_rates', [
            'iso_code' => 'US',
            'country_name' => 'United States',
            'rate_pence_per_segment' => 2,
            'source_price_gbp' => '0.015000',
            'is_active' => true,
        ]);

        $this->assertDatabaseMissing('sms_destination_rates', [
            'country_name' => 'Unknown',
        ]);
    }
}
