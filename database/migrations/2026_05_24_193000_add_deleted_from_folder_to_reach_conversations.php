<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reach_conversations')) {
            return;
        }

        Schema::table('reach_conversations', function (Blueprint $table): void {
            if (! Schema::hasColumn('reach_conversations', 'deleted_from_folder')) {
                $table->string('deleted_from_folder', 80)->nullable()->after('folder');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('reach_conversations') || ! Schema::hasColumn('reach_conversations', 'deleted_from_folder')) {
            return;
        }

        Schema::table('reach_conversations', function (Blueprint $table): void {
            $table->dropColumn('deleted_from_folder');
        });
    }
};
