<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reach_sms_templates')) {
            Schema::create('reach_sms_templates', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('name');
                $table->text('body')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index('name');
                $table->index('created_by_user_id');
            });
        }

        if (! Schema::hasTable('reach_automations')) {
            Schema::create('reach_automations', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('key')->unique();
                $table->text('description')->nullable();
                $table->string('channel', 16)->default('email');
                $table->string('trigger_event');
                $table->foreignId('email_template_id')->nullable()->constrained('reach_email_templates')->nullOnDelete();
                $table->foreignId('sms_template_id')->nullable()->constrained('reach_sms_templates')->nullOnDelete();
                $table->boolean('enabled')->default(false);
                $table->boolean('is_system')->default(false);
                $table->boolean('is_wired')->default(true);
                $table->string('status', 24)->default('draft');
                $table->unsignedInteger('delay_amount')->nullable();
                $table->string('delay_unit', 16)->nullable();
                $table->json('audience_rules')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['channel', 'status']);
                $table->index(['enabled', 'status']);
                $table->index('trigger_event');
                $table->index('is_system');
                $table->index('created_by_user_id');
                $table->index('updated_by_user_id');
            });
        }

        if (! Schema::hasTable('reach_automation_logs')) {
            Schema::create('reach_automation_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('reach_automation_id')->nullable()->constrained('reach_automations')->nullOnDelete();
                $table->string('automation_key')->nullable();
                $table->string('channel', 16);
                $table->string('recipient_email')->nullable();
                $table->string('recipient_phone')->nullable();
                $table->string('recipient_name')->nullable();
                $table->foreignId('gym_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('subject')->nullable();
                $table->text('preview')->nullable();
                $table->string('provider')->nullable();
                $table->string('provider_message_id')->nullable();
                $table->string('status', 24)->default('queued');
                $table->text('failure_reason')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('opened_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamps();

                $table->index(['automation_key', 'channel']);
                $table->index(['channel', 'status', 'created_at']);
                $table->index(['status', 'created_at']);
                $table->index('provider_message_id');
                $table->index('recipient_email');
                $table->index('recipient_phone');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reach_automation_logs');
        Schema::dropIfExists('reach_automations');
        Schema::dropIfExists('reach_sms_templates');
    }
};
