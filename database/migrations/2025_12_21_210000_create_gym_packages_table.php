<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_packages', function (Blueprint $table) {
            $table->id();

            // Public identifier for pricing pages / checkout.
            $table->string('code')->unique();

            $table->string('name');
            $table->text('description')->nullable();

            // Display + ordering
            $table->integer('display_order')->default(0);
            $table->boolean('is_active')->default(true);

            // Pricing (platform-side; not used for membership billing)
            $table->string('currency', 3)->default('GBP');
            $table->decimal('price', 10, 2)->default(0);
            $table->string('billing_period')->default('monthly'); // monthly|yearly

            // Feature flags + limits are flexible JSON so we can add features without migrations.
            $table->json('features')->nullable();
            $table->json('limits')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_packages');
    }
};
