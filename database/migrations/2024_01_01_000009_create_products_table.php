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
        // Product Categories
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->string('color')->default('#6b7280');
            $table->integer('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->index('gym_id');
            $table->unique(['gym_id', 'slug']);
        });

        // Products
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_category_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('uuid')->unique();
            
            // Basic info
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();
            
            // Pricing
            $table->decimal('price', 10, 2);
            $table->decimal('cost_price', 10, 2)->nullable();
            $table->string('currency', 3)->default('GBP');
            $table->decimal('tax_rate', 5, 2)->default(20.00); // UK VAT
            $table->boolean('price_includes_tax')->default(true);
            
            // Member discount
            $table->boolean('eligible_for_member_discount')->default(true);
            $table->decimal('member_discount_percentage', 5, 2)->nullable();
            $table->decimal('member_price', 10, 2)->nullable();
            
            // Inventory
            $table->boolean('track_inventory')->default(false);
            $table->integer('stock_quantity')->default(0);
            $table->integer('low_stock_threshold')->default(5);
            $table->boolean('allow_backorder')->default(false);
            
            // Type
            $table->string('product_type')->default('physical'); // physical, digital, service
            
            // Media
            $table->string('image_path')->nullable();
            $table->string('thumbnail_path')->nullable();
            
            // Display
            $table->integer('display_order')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->boolean('show_on_pos')->default(true);
            
            // Status
            $table->boolean('is_active')->default(true);
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('product_category_id');
            $table->index('sku');
            $table->index('barcode');
            $table->index(['gym_id', 'is_active']);
            $table->index(['gym_id', 'show_on_pos']);
            $table->unique(['gym_id', 'slug']);
            $table->unique(['gym_id', 'sku']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_categories');
    }
};