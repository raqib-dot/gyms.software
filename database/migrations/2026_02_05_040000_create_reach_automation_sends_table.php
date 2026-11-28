<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reach_automation_sends', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->string('automation_key');

            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('reach_email_template_id')->nullable();

            $table->string('status')->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->unique(['gym_id', 'automation_key', 'membership_id'], 'uniq_reach_auto_send');
            $table->index(['gym_id', 'automation_key', 'status'], 'reach_auto_send_gym_key_status_idx');
            $table->index('user_id');
            $table->index('reach_email_template_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reach_automation_sends');
    }
};
