<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('shop_products')) {
            return;
        }

        if (!Schema::hasColumn('shop_products', 'description_html')) {
            Schema::table('shop_products', function (Blueprint $table) {
                $table->longText('description_html')->nullable()->after('description');
            });
        }

        if (!Schema::hasColumn('shop_products', 'description_editor_state_json')) {
            Schema::table('shop_products', function (Blueprint $table) {
                $table->json('description_editor_state_json')->nullable()->after('description_html');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('shop_products')) {
            return;
        }

        $columns = array_values(array_filter([
            Schema::hasColumn('shop_products', 'description_html') ? 'description_html' : null,
            Schema::hasColumn('shop_products', 'description_editor_state_json') ? 'description_editor_state_json' : null,
        ]));

        if ($columns !== []) {
            Schema::table('shop_products', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
