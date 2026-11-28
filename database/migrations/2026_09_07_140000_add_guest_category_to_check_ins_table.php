<?php

use App\Support\Kiosk\VisitorCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Record which of the four tiles a site visitor tapped.
 *
 * The kiosk has always known — it is the first thing it asks — but only the
 * free-text reason survived the visit, and that reason is private to the gym.
 * Storing the tile itself lets the front desk and the sign-out sheet say who
 * somebody is here as without reading their reason back out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->string('guest_category', 20)->nullable()->after('guest_company');
        });

        // Visits already on the books: the reason each tile writes is still
        // recognisable, so the desk does not start from an empty column.
        DB::table('check_ins')
            ->where('is_guest', true)
            ->whereNull('guest_category')
            ->whereNotNull('guest_reason_for_visit')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $key = VisitorCategory::fromReason($row->guest_reason_for_visit);
                    if ($key === null) {
                        continue;
                    }

                    DB::table('check_ins')->where('id', $row->id)->update(['guest_category' => $key]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropColumn('guest_category');
        });
    }
};
