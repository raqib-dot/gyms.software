<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            // Token can be short (short_code), so require an additional secret.
            // Nullable during rollout; we'll backfill existing rows in the same migration.
            $table->char('secret_hash', 64)->nullable()->after('token_prefix');
            $table->text('secret_encrypted')->nullable()->after('secret_hash');
            $table->string('secret_prefix', 12)->nullable()->after('secret_encrypted');

            $table->index(['secret_hash']);
        });

        // Backfill existing links.
        DB::table('kiosk_links')
            ->whereNull('secret_hash')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $rawSecret = Str::random(32);

                    DB::table('kiosk_links')
                        ->where('id', $row->id)
                        ->update([
                            'secret_hash' => hash('sha256', $rawSecret),
                            'secret_encrypted' => Crypt::encryptString($rawSecret),
                            'secret_prefix' => substr($rawSecret, 0, 12),
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->dropIndex(['secret_hash']);
            $table->dropColumn(['secret_hash', 'secret_encrypted', 'secret_prefix']);
        });
    }
};
