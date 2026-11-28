<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Membership Plans
        Schema::create('membership_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->uuid('uuid')->unique();

            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->json('features')->nullable();

            $table->decimal('price', 10, 2);
            $table->string('currency', 3)->default('GBP');
            $table->string('billing_period')->default('monthly');
            $table->integer('billing_interval')->default(1);

            $table->integer('duration_days')->nullable();
            $table->boolean('auto_renew')->default(true);

            // If true, members on this plan can access linked gyms (network membership).
            $table->boolean('allows_linked_gym_access')->default(false);

            // Optional: restrict linked-gym access to a subset of gyms.
            $table->json('linked_gym_access_gym_ids')->nullable();

            $table->boolean('has_class_access')->default(true);
            $table->integer('class_bookings_per_period')->nullable();
            $table->integer('visit_limit_per_period')->nullable();
            $table->boolean('has_trainer_access')->default(false);
            $table->integer('trainer_sessions_per_period')->nullable();
            $table->boolean('has_epos_discount')->default(false);
            $table->decimal('epos_discount_percentage', 5, 2)->default(0);

            $table->json('access_hours')->nullable();
            $table->boolean('has_24_7_access')->default(false);

            $table->integer('max_members')->nullable();
            $table->integer('current_member_count')->default(0);
            $table->integer('max_access_per_day')->nullable();

            $table->boolean('is_featured')->default(false);
            $table->integer('display_order')->default(0);
            $table->string('badge_text')->nullable();
            $table->string('badge_color')->nullable();

            $table->boolean('is_active')->default(true);
            $table->boolean('is_visible')->default(true);
            $table->string('audience', 20)->default('anyone');
            $table->timestamp('available_from')->nullable();
            $table->timestamp('available_until')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index(['gym_id', 'is_active']);
            $table->index(['gym_id', 'is_visible']);
            $table->unique(['gym_id', 'slug']);
        });

        // Memberships
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('membership_plan_id');

            $table->string('membership_number')->unique();
            $table->string('status')->default('pending');

            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_billing_date')->nullable();
            $table->unsignedTinyInteger('billing_day')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('dormant_at')->nullable();
            $table->string('dormant_reason')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('renewed_at')->nullable();
            $table->timestamp('expiry_reminder_sent_at')->nullable();

            $table->integer('pause_days_used')->default(0);
            $table->integer('pause_days_allowed')->default(30);
            $table->date('pause_resume_date')->nullable();

            $table->integer('classes_booked_this_period')->default(0);
            $table->integer('trainer_sessions_this_period')->default(0);
            $table->integer('check_ins_this_period')->default(0);
            $table->timestamp('last_check_in_at')->nullable();

            $table->decimal('price_paid', 10, 2)->default(0);
            $table->decimal('price_at_signup', 10, 2)->nullable();
            $table->string('currency', 3)->default('GBP');
            $table->string('payment_method')->nullable();
            $table->boolean('auto_renew')->default(true);
            $table->integer('renewal_count')->default(0);
            $table->date('last_billing_date')->nullable();
            $table->timestamp('last_payment_date')->nullable();
            $table->string('gocardless_subscription_id')->nullable();
            $table->string('gocardless_mandate_id')->nullable();
            $table->string('mandate_setup_url')->nullable();
            $table->string('mandate_setup_id')->nullable();

            $table->string('cancellation_reason')->nullable();
            $table->text('cancellation_notes')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();

            $table->unsignedBigInteger('previous_plan_id')->nullable();
            $table->unsignedBigInteger('pending_plan_id')->nullable();
            $table->date('plan_change_effective_date')->nullable();
            $table->timestamp('plan_changed_at')->nullable();

            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index('membership_plan_id');
            $table->index('status');
            $table->index('start_date');
            $table->index('end_date');
            $table->index('next_billing_date');
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        // Gym Classes
        Schema::create('gym_classes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->uuid('uuid')->unique();

            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->text('short_description')->nullable();

            $table->string('category')->nullable();
            $table->string('difficulty_level')->default('all');
            $table->integer('duration_minutes')->default(60);
            $table->integer('max_capacity')->default(20);
            $table->integer('min_capacity')->default(1);

            $table->boolean('requires_booking')->default(true);
            $table->integer('booking_opens_hours')->default(168);
            $table->integer('booking_closes_hours')->default(1);
            $table->integer('cancellation_hours')->default(12);
            $table->boolean('allows_waitlist')->default(true);
            $table->integer('waitlist_max')->default(5);

            $table->boolean('requires_membership')->default(true);
            $table->json('allowed_membership_plans')->nullable();
            $table->boolean('requires_equipment')->default(false);
            $table->json('required_equipment')->nullable();

            $table->boolean('allow_drop_in')->default(false);
            $table->decimal('drop_in_price', 8, 2)->nullable();
            $table->string('currency', 3)->default('GBP');

            $table->string('image_path')->nullable();
            $table->string('thumbnail_path')->nullable();
            $table->string('video_url')->nullable();

            $table->string('color')->default('#3b82f6');
            $table->boolean('is_featured')->default(false);
            $table->integer('display_order')->default(0);

            $table->boolean('is_active')->default(true);
            $table->boolean('is_visible')->default(true);

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('category');
            $table->index(['gym_id', 'is_active']);
            $table->index(['gym_id', 'is_visible']);
            $table->unique(['gym_id', 'slug']);
        });

        // Class Schedules
        Schema::create('class_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('gym_class_id');
            $table->unsignedBigInteger('trainer_id')->nullable();
            $table->uuid('uuid')->unique();

            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->integer('duration_minutes');

            $table->integer('max_capacity')->nullable();
            $table->string('location')->nullable();
            $table->text('notes')->nullable();

            $table->boolean('is_recurring')->default(false);
            $table->string('recurrence_rule')->nullable();
            $table->unsignedBigInteger('parent_schedule_id')->nullable();

            $table->integer('booked_count')->default(0);
            $table->integer('waitlist_count')->default(0);
            $table->integer('attended_count')->default(0);

            $table->string('status')->default('scheduled');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();

            $table->unsignedBigInteger('substitute_trainer_id')->nullable();
            $table->boolean('is_substitute')->default(false);

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('gym_class_id');
            $table->index('trainer_id');
            $table->index('starts_at');
            $table->index('ends_at');
            $table->index('status');
            $table->index(['gym_id', 'starts_at']);
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'gym_class_id', 'starts_at']);
            $table->index(['trainer_id', 'starts_at']);
        });

        // Class Bookings
        Schema::create('class_bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('class_schedule_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('membership_id')->nullable();

            $table->string('booking_reference')->unique();
            $table->string('status')->default('confirmed');
            $table->integer('waitlist_position')->nullable();

            $table->timestamp('booked_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->string('cancellation_reason')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->boolean('late_cancellation')->default(false);

            $table->boolean('is_paid')->default(false);
            $table->decimal('amount_paid', 8, 2)->nullable();
            $table->string('payment_method')->nullable();
            $table->unsignedBigInteger('transaction_id')->nullable();

            $table->text('notes')->nullable();
            $table->text('staff_notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('class_schedule_id');
            $table->index('user_id');
            $table->index('membership_id');
            $table->index('status');
            $table->index('booked_at');
            $table->index(['gym_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['class_schedule_id', 'status']);
            $table->unique(['class_schedule_id', 'user_id'], 'unique_booking_per_user');
        });

        // Check-ins
        Schema::create('check_ins', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('membership_id')->nullable();

            $table->string('check_in_method')->default('pin');

            // Attempt tracking
            $table->string('status')->default('success')->comment('success, failed');
            $table->string('failure_reason')->nullable();

            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();

            $table->integer('duration_minutes')->nullable();

            $table->string('terminal_id')->nullable();
            $table->string('location')->nullable();
            $table->string('ip_address')->nullable();

            $table->boolean('is_valid')->default(true);
            $table->string('validation_status')->default('valid');
            $table->text('validation_message')->nullable();

            $table->boolean('is_manual_override')->default(false);
            $table->unsignedBigInteger('override_by')->nullable();
            $table->text('override_reason')->nullable();

            $table->unsignedBigInteger('webcam_capture_id')->nullable();

            $table->boolean('is_guest')->default(false);
            $table->string('guest_name')->nullable();
            $table->string('guest_phone')->nullable();

            $table->timestamps();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index('membership_id');
            $table->index('checked_in_at');
            $table->index('check_in_method');
            $table->index(['gym_id', 'checked_in_at']);
            $table->index(['user_id', 'checked_in_at']);
        });

        // Product Categories
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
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
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->uuid('uuid')->unique();

            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();

            $table->decimal('price', 10, 2);
            $table->decimal('cost_price', 10, 2)->nullable();
            $table->string('currency', 3)->default('GBP');
            $table->decimal('tax_rate', 5, 2)->default(20.00);
            $table->boolean('price_includes_tax')->default(true);

            $table->boolean('eligible_for_member_discount')->default(true);
            $table->decimal('member_discount_percentage', 5, 2)->nullable();
            $table->decimal('member_price', 10, 2)->nullable();

            $table->boolean('track_inventory')->default(false);
            $table->integer('stock_quantity')->default(0);
            $table->integer('low_stock_threshold')->default(5);
            $table->boolean('allow_backorder')->default(false);

            $table->string('product_type')->default('physical');

            $table->string('image_path')->nullable();
            $table->string('thumbnail_path')->nullable();

            $table->integer('display_order')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->boolean('show_on_pos')->default(true);

            $table->boolean('is_active')->default(true);

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('product_category_id');
            $table->index('sku');
            $table->index('barcode');
            $table->index(['gym_id', 'is_active']);
            $table->index(['gym_id', 'show_on_pos']);
            $table->unique(['gym_id', 'slug']);
            $table->unique(['gym_id', 'sku']);
        });

        // Transactions
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->unsignedBigInteger('membership_id')->nullable();

            $table->string('transaction_number')->unique();
            $table->string('receipt_number')->nullable();

            $table->string('type')->default('sale');
            $table->string('source')->default('pos');

            $table->decimal('subtotal', 10, 2);
            $table->decimal('tax_amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('total_amount', 10, 2);
            $table->string('currency', 3)->default('GBP');

            $table->string('discount_type')->nullable();
            $table->decimal('discount_value', 10, 2)->nullable();
            $table->string('discount_reason')->nullable();
            $table->string('discount_code')->nullable();

            $table->string('payment_status')->default('pending');
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_due', 10, 2)->default(0);
            $table->decimal('change_given', 10, 2)->default(0);

            $table->string('status')->default('completed');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->text('void_reason')->nullable();

            $table->unsignedBigInteger('original_transaction_id')->nullable();

            $table->string('terminal_id')->nullable();
            $table->string('location')->nullable();

            $table->text('notes')->nullable();
            $table->text('staff_notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index('staff_id');
            $table->index('transaction_number');
            $table->index('type');
            $table->index('status');
            $table->index('payment_status');
            $table->index('created_at');
            $table->index(['gym_id', 'created_at']);
            $table->index(['gym_id', 'status']);
        });

        // Transaction Items
        Schema::create('transaction_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('transaction_id');
            $table->unsignedBigInteger('product_id')->nullable();

            $table->string('name');
            $table->string('sku')->nullable();
            $table->text('description')->nullable();
            $table->string('item_type')->default('product');

            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 10, 2);
            $table->decimal('tax_rate', 5, 2)->default(20.00);
            $table->decimal('tax_amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('line_total', 10, 2);

            $table->unsignedBigInteger('membership_plan_id')->nullable();
            $table->unsignedBigInteger('class_booking_id')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index('transaction_id');
            $table->index('product_id');
        });

        // Payments
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->unsignedBigInteger('membership_id')->nullable();

            $table->string('payment_reference')->unique();

            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('GBP');

            $table->string('payment_method');
            $table->string('payment_type')->default('one_time');

            $table->string('status')->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->string('failure_code')->nullable();

            $table->string('card_brand')->nullable();
            $table->string('card_last_four', 4)->nullable();
            $table->string('card_exp_month', 2)->nullable();
            $table->string('card_exp_year', 4)->nullable();

            $table->string('gocardless_payment_id')->nullable();
            $table->string('gocardless_mandate_id')->nullable();
            $table->string('gocardless_customer_id')->nullable();
            $table->string('gocardless_status')->nullable();
            $table->timestamp('gocardless_charge_date')->nullable();

            $table->string('tide_payment_id')->nullable();
            $table->string('tide_status')->nullable();

            $table->decimal('cash_received', 10, 2)->nullable();
            $table->decimal('cash_change', 10, 2)->nullable();

            $table->unsignedBigInteger('original_payment_id')->nullable();
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->boolean('is_fully_refunded')->default(false);

            $table->unsignedBigInteger('processed_by')->nullable();
            $table->string('terminal_id')->nullable();

            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();

            $table->json('webhook_data')->nullable();
            $table->timestamp('webhook_received_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index('transaction_id');
            $table->index('membership_id');
            $table->index('payment_reference');
            $table->index('payment_method');
            $table->index('status');
            $table->index('gocardless_payment_id');
            $table->index('gocardless_mandate_id');
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'created_at']);
            $table->index(['user_id', 'status']);
        });

        // Feedback
        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id')->nullable();

            $table->string('type')->default('general');
            $table->string('subject');
            $table->text('message');

            $table->tinyInteger('rating')->nullable();
            $table->string('category')->nullable();

            $table->unsignedBigInteger('class_booking_id')->nullable();
            $table->unsignedBigInteger('trainer_id')->nullable();
            $table->unsignedBigInteger('class_schedule_id')->nullable();

            $table->boolean('is_anonymous')->default(false);
            $table->string('contact_email')->nullable();
            $table->string('contact_phone')->nullable();
            $table->string('contact_name')->nullable();
            $table->boolean('wants_response')->default(true);

            $table->string('status')->default('new');
            $table->string('priority')->default('normal');

            $table->text('response')->nullable();
            $table->unsignedBigInteger('responded_by')->nullable();
            $table->timestamp('responded_at')->nullable();

            $table->text('resolution_notes')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->text('internal_notes')->nullable();

            $table->boolean('is_public')->default(false);
            $table->boolean('is_featured')->default(false);

            $table->json('attachments')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index('type');
            $table->index('category');
            $table->index('status');
            $table->index('priority');
            $table->index('rating');
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'type']);
            $table->index(['gym_id', 'rating']);
        });

        // Feedback internal notes
        Schema::create('feedback_internal_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('feedback_id');
            $table->unsignedBigInteger('user_id');

            $table->text('message');
            $table->boolean('is_visible_to_member')->default(false);

            $table->timestamps();

            $table->index(['feedback_id', 'created_at']);
        });

        // Login attempts
        Schema::create('login_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();

            $table->string('type')->default('login');
            $table->string('method')->default('email');
            $table->string('status')->default('pending');

            $table->string('email')->nullable();
            $table->string('pin_code', 6)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('location')->nullable();
            $table->string('device_type')->nullable();

            $table->text('failure_reason')->nullable();
            $table->integer('failed_attempts')->default(0);
            $table->timestamp('blocked_until')->nullable();

            $table->timestamps();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index('type');
            $table->index('status');
            $table->index('created_at');
            $table->index(['gym_id', 'created_at']);
            $table->index(['user_id', 'type', 'created_at']);
        });

        // Audit logs
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('gym_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();

            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
            $table->string('event');

            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->text('url')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index('gym_id');
            $table->index('user_id');
            $table->index(['auditable_type', 'auditable_id']);
            $table->index('event');
            $table->index('created_at');
            $table->index(['gym_id', 'created_at']);
        });

        // Passes
        Schema::create('passes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id');
            $table->uuid('uuid')->unique();

            $table->enum('type', ['day', 'multi_day', 'trainer_bundle', 'class', 'trial']);
            $table->string('label')->nullable();
            $table->integer('total_quantity');
            $table->integer('remaining');
            $table->decimal('price', 10, 2)->nullable();
            $table->timestamp('purchased_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['gym_id', 'user_id']);
            $table->index(['gym_id', 'is_active', 'expires_at']);
        });

        // Pass usages
        Schema::create('pass_usages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('pass_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('check_in_id')->nullable();
            $table->unsignedBigInteger('class_booking_id')->nullable();

            $table->integer('quantity_used')->default(1);
            $table->string('reason')->nullable();
            $table->timestamp('used_at');

            $table->timestamps();

            $table->index(['gym_id', 'pass_id']);
            $table->index(['used_at']);
        });

        // Terminals
        Schema::create('terminals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->uuid('uuid')->unique();

            $table->string('name');
            $table->string('location')->nullable();
            $table->enum('device_type', ['kiosk', 'turnstile_controller', 'card_reader', 'biometric_scanner']);
            $table->enum('status', ['online', 'offline', 'error', 'maintenance'])->default('offline');
            $table->string('ip_address')->nullable();
            $table->string('mac_address')->nullable();
            $table->string('firmware_version')->nullable();
            $table->json('capabilities')->nullable();
            $table->json('settings')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['gym_id', 'status']);
        });

        // Turnstile events
        Schema::create('turnstile_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('check_in_id')->nullable();

            $table->enum('event_type', [
                'unlock_request',
                'unlock_success',
                'unlock_failure',
                'door_open',
                'door_closed',
                'emergency_unlock',
                'tailgate_detected',
                'timeout',
                'manual_override',
            ]);
            $table->boolean('success')->default(false);
            $table->json('details')->nullable();
            $table->string('error_message')->nullable();

            $table->timestamp('event_at');
            $table->timestamps();

            $table->index(['gym_id', 'terminal_id', 'event_at']);
            $table->index(['event_type', 'event_at']);
        });

        // Webcam captures
        Schema::create('webcam_captures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('terminal_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('check_in_id')->nullable();

            $table->string('s3_key');
            $table->string('local_path')->nullable();
            $table->enum('reason', [
                'failed_pin',
                'failed_fingerprint',
                'expired_membership',
                'no_pass_remaining',
                'unknown_member',
                'manual_capture',
                'security_check',
            ]);
            $table->timestamp('captured_at');
            $table->boolean('reviewed')->default(false);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['gym_id', 'captured_at']);
            $table->index(['gym_id', 'reviewed']);
        });

        // Incidents
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gym_id');
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('reported_by_user_id')->nullable();
            $table->unsignedBigInteger('related_member_id')->nullable();

            $table->enum('type', [
                'injury',
                'harassment',
                'equipment_failure',
                'theft',
                'security_breach',
                'health_emergency',
                'property_damage',
                'policy_violation',
                'other',
            ]);
            $table->enum('severity', ['low', 'medium', 'high', 'critical']);
            $table->string('title');
            $table->text('description');
            $table->string('location')->nullable();
            $table->timestamp('occurred_at');
            $table->json('witnesses')->nullable();
            $table->enum('status', ['reported', 'investigating', 'resolved', 'closed'])->default('reported');
            $table->text('resolution')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['gym_id', 'type', 'status']);
            $table->index(['gym_id', 'severity']);
            $table->index(['occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidents');
        Schema::dropIfExists('webcam_captures');
        Schema::dropIfExists('turnstile_events');
        Schema::dropIfExists('terminals');
        Schema::dropIfExists('pass_usages');
        Schema::dropIfExists('passes');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('login_attempts');
        Schema::dropIfExists('feedback_internal_notes');
        Schema::dropIfExists('feedback');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('transaction_items');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('check_ins');
        Schema::dropIfExists('class_bookings');
        Schema::dropIfExists('class_schedules');
        Schema::dropIfExists('gym_classes');
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('membership_plans');
    }
};
