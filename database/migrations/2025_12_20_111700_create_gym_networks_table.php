<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_networks', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name')->nullable();

            // If true: gyms in this network share one dataset (tenant scope is gym_id IN (...)).
            $table->boolean('share_dataset')->default(false);

            // Only required when share_dataset=true. Unique when present.
            $table->string('tenant_database')->nullable()->unique();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_networks');
    }
};
