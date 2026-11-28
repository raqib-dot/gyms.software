<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Platform email packages: a priced monthly email allowance a gym can
        // be assigned. The allowance is enforced by GymEmailLimitService in
        // place of the gym's SaaS-package monthly_email_limit baseline.
        Schema::create('email_packages', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            // null = unlimited sends for the month.
            $table->unsignedInteger('monthly_email_limit')->nullable();
            // Same money convention as gym_packages: major units + currency.
            $table->decimal('price', 10, 2)->default(0);
            $table->char('currency', 3)->default('GBP');
            $table->string('billing_period', 20)->default('monthly');
            $table->string('stripe_price_id')->nullable();
            $table->string('status', 20)->default('draft')->index();
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('trial_days')->nullable();
            $table->integer('display_order')->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One current email-package assignment per gym. Re-assigning a gym
        // updates this row; history lives in the audit log. restrictOnDelete
        // makes it impossible to delete a package that still has assignments.
        Schema::create('email_package_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('email_package_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['email_package_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_package_assignments');
        Schema::dropIfExists('email_packages');
    }
};
