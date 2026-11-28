<?php

use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The platform prices its own packages and add-ons in USD, so the catalogue
 * tables should default to USD rather than GBP.
 *
 * Only the platform's price list moves. A gym's member-facing currency
 * (gyms.currency, membership_plans, products, payments) is a separate concept
 * and is deliberately left alone.
 *
 * Only the defaults move. Existing rows are deliberately left as they are:
 * the shipped add-ons are priced in GBP with no USD or EUR entry in their
 * `prices` JSON, so relabelling them to USD would take GBP and EUR add-on
 * pricing away from British and European gyms entirely rather than convert
 * it. Those rows should be re-priced with real USD amounts instead.
 */
return new class extends Migration
{
    /**
     * currency columns on the platform's own price list.
     *
     * @var array<int, string>
     */
    private const TABLES = ['gym_packages', 'package_addons', 'gym_package_addons'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $this->setCurrencyDefault($table, PlatformCurrency::USD);
        }

    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            $this->setCurrencyDefault($table, PlatformCurrency::GBP);
        }
    }

    /**
     * Change only the column's default. Rewriting the whole column definition
     * would risk losing its type or nullability across MySQL versions.
     */
    private function setCurrencyDefault(string $table, string $currency): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'currency')) {
            return;
        }

        // DDL cannot take bound parameters, so the value is inlined. It comes
        // from PlatformCurrency, never from a request, and is checked against
        // the supported list anyway before it reaches the statement.
        if (! in_array($currency, PlatformCurrency::SUPPORTED, true)) {
            throw new InvalidArgumentException("Refusing to default currency to [{$currency}].");
        }

        DB::statement(sprintf(
            "ALTER TABLE `%s` ALTER COLUMN `currency` SET DEFAULT '%s'",
            $table,
            $currency
        ));
    }
};
