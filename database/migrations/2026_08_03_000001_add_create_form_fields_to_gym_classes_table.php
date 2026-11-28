<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('gym_classes', function (Blueprint $table) {
            // Default instructor shown on the class type; sessions can still override per schedule.
            $table->foreignId('default_trainer_id')
                ->nullable()
                ->after('category')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('location', 100)->nullable()->after('difficulty_level');
            $table->json('tags')->nullable()->after('location');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gym_classes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_trainer_id');
            $table->dropColumn(['location', 'tags']);
        });
    }
};
