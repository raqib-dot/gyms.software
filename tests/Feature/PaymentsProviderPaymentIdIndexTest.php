<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every GoCardless and Stripe webhook event, and a command that runs each
 * minute, finds a payment by the provider's id for it. Without an index that
 * lookup reads every payment the gym has.
 */
class PaymentsProviderPaymentIdIndexTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATIONS = [
        'migrations/2026_10_03_211000_index_payments_by_provider_payment_id.php',
        'migrations/tenant/2026_10_03_211000_index_payments_by_provider_payment_id.php',
    ];

    public function test_payments_are_indexed_by_provider_payment_id(): void
    {
        $this->assertCount(1, $this->indexesLeadingWithProviderPaymentId());
    }

    public function test_running_either_migration_again_adds_no_second_index(): void
    {
        foreach (self::MIGRATIONS as $file) {
            (require database_path($file))->up();
        }

        $this->assertCount(1, $this->indexesLeadingWithProviderPaymentId());
    }

    public function test_either_migration_can_be_rolled_back_and_run_again(): void
    {
        foreach (self::MIGRATIONS as $file) {
            $migration = require database_path($file);

            try {
                $migration->down();
                $this->assertCount(0, $this->indexesLeadingWithProviderPaymentId(), $file);

                // Rolling back twice must not fail on the missing index.
                $migration->down();
            } finally {
                $migration->up();
            }

            $this->assertCount(1, $this->indexesLeadingWithProviderPaymentId(), $file);
        }
    }

    /**
     * @return list<string>
     */
    private function indexesLeadingWithProviderPaymentId(): array
    {
        $names = [];

        foreach (Schema::getIndexes('payments') as $index) {
            if (strcasecmp((string) ($index['columns'][0] ?? ''), 'provider_payment_id') === 0) {
                $names[] = (string) $index['name'];
            }
        }

        return $names;
    }
}
