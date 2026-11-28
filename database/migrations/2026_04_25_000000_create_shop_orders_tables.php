<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('order_number')->nullable()->unique();
            $table->foreignId('gym_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('gym_uuid')->nullable();
            $table->string('gym_name');
            $table->string('gym_email')->nullable();
            $table->string('gym_subdomain')->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('owner_uuid')->nullable();
            $table->string('owner_name');
            $table->string('owner_email');
            $table->string('status', 30)->default('pending');
            $table->string('currency', 3)->default('GBP');
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->text('customer_note')->nullable();
            $table->text('admin_note')->nullable();
            $table->string('source_node_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['gym_uuid', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('shop_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_product_id')->nullable()->constrained('shop_products')->nullOnDelete();
            $table->uuid('product_uuid')->nullable();
            $table->string('product_name');
            $table->string('sku')->nullable();
            $table->string('currency', 3)->default('GBP');
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 10, 2)->default(0);
            $table->json('product_snapshot')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_items');
        Schema::dropIfExists('shop_orders');
    }
};
