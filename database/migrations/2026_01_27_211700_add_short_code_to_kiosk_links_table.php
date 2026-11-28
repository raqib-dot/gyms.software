<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            // Short, human-enterable setup code for kiosk apps.
            // Nullable during rollout; we'll backfill existing rows in the same migration.
            $table->string('short_code', 16)->nullable()->unique()->after('type');
        });

        // Backfill existing links.
        // NOTE: unique indexes typically allow multiple NULLs; this loop assigns codes to all rows
        // so old kiosk URLs can start using the short form immediately.
        DB::table('kiosk_links')
            ->whereNull('short_code')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $code = null;

                    // Try a handful of candidates before giving up.
                    for ($i = 0; $i < 20; $i++) {
                        // 10 chars base62 (uppercased for readability)
                        $candidate = strtoupper(Str::random(10));
                        $exists = DB::table('kiosk_links')->where('short_code', $candidate)->exists();
                        if (!$exists) {
                            $code = $candidate;
                            break;
                        }
                    }

                    if (!$code) {
                        throw new RuntimeException('Failed to generate unique kiosk short code');
                    }

                    DB::table('kiosk_links')
                        ->where('id', $row->id)
                        ->update(['short_code' => $code]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->dropUnique(['short_code']);
            $table->dropColumn('short_code');
        });
    }
};
