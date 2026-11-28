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
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->integer('quantity_change');
            $table->integer('old_quantity');
            $table->integer('new_quantity');

            $table->string('reason');
            $table->text('notes')->nullable();

            $table->foreignId('adjusted_by')->nullable()->constrained('users')->nullOnDelete();

            // This is an append-only log table; we only need created_at.
            $table->timestamp('created_at');

            $table->index(['gym_id', 'product_id']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
    }
};
