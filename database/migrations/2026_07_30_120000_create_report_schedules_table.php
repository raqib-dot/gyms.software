<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // Which admin report this schedule sends, e.g. "gyms".
            $table->string('report_key', 40);
            $table->string('name');

            // The report filters captured when the schedule was saved.
            $table->json('filters')->nullable();

            $table->string('frequency', 10)->default('weekly');
            $table->unsignedTinyInteger('day_of_week')->nullable();
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->time('send_at')->default('07:00:00');
            $table->string('timezone', 64)->default('UTC');

            $table->json('recipients');
            $table->boolean('is_active')->default(true);

            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 20)->nullable();
            $table->text('last_error')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['report_key', 'is_active']);
            $table->index(['is_active', 'next_run_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
    }
};
