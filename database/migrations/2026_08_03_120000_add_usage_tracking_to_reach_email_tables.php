<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two columns the Email Templates page needs so it can report facts instead of
 * guesses: who saved a template last, and which template a campaign was built
 * from. Neither was written down before, so both start empty and fill in as
 * templates are edited and campaigns are created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reach_email_templates', function (Blueprint $table) {
            if (! Schema::hasColumn('reach_email_templates', 'updated_by_user_id')) {
                $table->unsignedBigInteger('updated_by_user_id')->nullable()->after('created_by_user_id');
                $table->index('updated_by_user_id');
            }
        });

        Schema::table('reach_email_campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('reach_email_campaigns', 'source_template_id')) {
                $table->unsignedBigInteger('source_template_id')->nullable()->after('html');
                $table->index('source_template_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reach_email_templates', function (Blueprint $table) {
            if (Schema::hasColumn('reach_email_templates', 'updated_by_user_id')) {
                $table->dropIndex(['updated_by_user_id']);
                $table->dropColumn('updated_by_user_id');
            }
        });

        Schema::table('reach_email_campaigns', function (Blueprint $table) {
            if (Schema::hasColumn('reach_email_campaigns', 'source_template_id')) {
                $table->dropIndex(['source_template_id']);
                $table->dropColumn('source_template_id');
            }
        });
    }
};
