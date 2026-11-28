<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Make gym_id nullable in Reach tables to support platform-level
 * templates/campaigns (software admin reaching gym owners).
 *
 * When gym_id is NULL, the template/campaign is platform-wide (admin-owned).
 * When gym_id is set, it belongs to that specific gym (gym-owner-owned).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reach_email_templates', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable()->change();
        });

        Schema::table('reach_email_campaigns', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable()->change();
        });

        Schema::table('reach_email_campaign_recipients', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable()->change();
        });

        Schema::table('reach_automation_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Note: Reversing this would fail if NULL rows exist.
        // In practice, we'd need to delete or update those rows first.
        Schema::table('reach_email_templates', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable(false)->change();
        });

        Schema::table('reach_email_campaigns', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable(false)->change();
        });

        Schema::table('reach_email_campaign_recipients', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable(false)->change();
        });

        Schema::table('reach_automation_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('gym_id')->nullable(false)->change();
        });
    }
};
