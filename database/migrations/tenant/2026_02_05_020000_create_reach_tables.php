<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reach_email_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->uuid('uuid')->unique();

            $table->string('name');
            $table->string('subject')->nullable();

            // GrapesJS project JSON (blocks/components)
            $table->json('editor_state_json')->nullable();

            // Exported HTML used for actual sending.
            $table->longText('html')->nullable();

            $table->unsignedBigInteger('created_by_user_id')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['gym_id', 'name']);
            $table->index('created_by_user_id');
        });

        Schema::create('reach_email_campaigns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->uuid('uuid')->unique();

            $table->string('name')->nullable();
            $table->string('segment_key');
            $table->string('subject');

            $table->json('editor_state_json')->nullable();
            $table->longText('html')->nullable();

            $table->boolean('replies_enabled')->default(false);
            $table->boolean('is_marketing')->default(false);

            $table->string('status')->default('draft');
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->unsignedBigInteger('created_by_user_id')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'segment_key']);
            $table->index('created_by_user_id');
        });

        Schema::create('reach_email_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('reach_email_campaign_id');
            $table->unsignedBigInteger('user_id')->nullable();

            $table->string('email');
            $table->string('status')->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->unique(['reach_email_campaign_id', 'user_id'], 'uniq_reach_campaign_user');
            $table->index(['gym_id', 'reach_email_campaign_id'], 'reach_recip_gym_campaign_idx');
            $table->index(['gym_id', 'status']);
            $table->index('email');
        });

        Schema::create('reach_automation_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->string('automation_key');

            $table->boolean('enabled')->default(false);

            $table->unsignedBigInteger('reach_email_template_id')->nullable();

            $table->timestamps();

            $table->unique(['gym_id', 'automation_key']);
            $table->index(['gym_id', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reach_automation_settings');
        Schema::dropIfExists('reach_email_campaign_recipients');
        Schema::dropIfExists('reach_email_campaigns');
        Schema::dropIfExists('reach_email_templates');
    }
};
