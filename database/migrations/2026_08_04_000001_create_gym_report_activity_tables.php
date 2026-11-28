<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gym-side report activity: a log of every export a gym runs, and the
     * gym's own emailed report schedules. The admin node has its own separate
     * report_schedules table; these are per-gym.
     */
    public function up(): void
    {
        Schema::create('gym_report_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('report_type'); // overview, revenue, memberships, attendance, classes
            $table->string('format', 10); // csv, pdf
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->timestamps();

            $table->index(['gym_id', 'created_at']);
        });

        Schema::create('gym_report_schedules', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('report_type'); // overview, revenue, memberships, attendance, classes
            $table->string('frequency'); // daily, weekly, monthly
            $table->unsignedTinyInteger('day_of_week')->nullable(); // 0 (Sun) - 6 (Sat)
            $table->unsignedTinyInteger('day_of_month')->nullable(); // 1 - 28
            $table->time('send_at')->default('07:00:00');
            $table->string('timezone')->default('UTC');
            $table->json('recipients');
            $table->boolean('is_active')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status')->nullable(); // sent, failed
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index('gym_id');
            $table->index(['is_active', 'next_run_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_report_schedules');
        Schema::dropIfExists('gym_report_exports');
    }
};
