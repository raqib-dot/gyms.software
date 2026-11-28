<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_package_addons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('status', 40)->default('inactive');
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedInteger('unit_amount_pence')->default(0);
            $table->char('currency', 3)->default('GBP');
            $table->string('stripe_price_id')->nullable();
            $table->string('stripe_subscription_item_id')->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index('gym_id');
            $table->unique(['gym_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_package_addons');
    }
};
