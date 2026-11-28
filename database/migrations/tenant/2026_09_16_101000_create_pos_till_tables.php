<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The same till tables on a gym running its own database.
 *
 * Tenant databases are migrated from this directory alone, so the copies under
 * database/migrations never reach them, and a till on a tenant gym would fail
 * on its first write.
 *
 * Foreign keys are left off here the way the rest of the tenant schema leaves
 * them off: users and stripe_terminal_readers live on the central connection,
 * so a constraint pointing at them cannot exist in this database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_registers')) {
            Schema::create('pos_registers', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->uuid('uuid')->unique();
                $table->string('name');
                $table->string('code', 32);
                $table->boolean('is_active')->default(true);
                $table->decimal('default_float', 10, 2)->default(0);
                $table->unsignedBigInteger('kiosk_link_id')->nullable();
                $table->unsignedBigInteger('stripe_terminal_reader_id')->nullable();
                $table->json('settings')->nullable();
                $table->timestamps();

                $table->unique(['gym_id', 'code']);
                $table->index(['gym_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('pos_register_users')) {
            Schema::create('pos_register_users', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('pos_register_id');
                $table->unsignedBigInteger('user_id');
                $table->boolean('can_discount')->default(false);
                $table->boolean('can_refund')->default(false);
                $table->timestamps();

                $table->unique(['pos_register_id', 'user_id']);
                $table->index(['gym_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('pos_register_sessions')) {
            Schema::create('pos_register_sessions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('pos_register_id');
                $table->unsignedBigInteger('opened_by_user_id')->nullable();
                $table->unsignedBigInteger('closed_by_user_id')->nullable();
                $table->timestamp('opened_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->decimal('opening_float', 10, 2)->default(0);
                $table->decimal('closing_float', 10, 2)->nullable();
                $table->decimal('counted_total', 10, 2)->nullable();
                $table->decimal('expected_total', 10, 2)->nullable();
                $table->decimal('variance', 10, 2)->nullable();
                $table->json('summary')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['gym_id', 'pos_register_id', 'closed_at']);
                $table->index(['gym_id', 'opened_at']);
            });
        }

        if (! Schema::hasTable('pos_register_active_sessions')) {
            Schema::create('pos_register_active_sessions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('pos_register_id');
                $table->string('session_instance_id', 64);
                $table->string('device_id', 64)->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->string('ip_address', 64)->nullable();
                $table->string('mode', 16)->default('owner');
                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->timestamp('terminated_at')->nullable();
                $table->string('terminated_reason', 191)->nullable();
                $table->unsignedBigInteger('terminated_by_user_id')->nullable();
                $table->timestamps();

                $table->unique(['gym_id', 'pos_register_id', 'session_instance_id'], 'pos_active_sessions_instance_unq');
                $table->index(['gym_id', 'pos_register_id', 'last_heartbeat_at'], 'pos_active_sessions_heartbeat_idx');
            });
        }

        if (! Schema::hasTable('pos_cash_movements')) {
            Schema::create('pos_cash_movements', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('pos_register_id');
                $table->unsignedBigInteger('pos_register_session_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->enum('type', ['drop', 'pickup', 'paid_in', 'paid_out', 'no_sale']);
                $table->decimal('amount', 10, 2)->default(0);
                $table->string('reason', 240)->nullable();
                $table->timestamp('occurred_at')->nullable();
                $table->timestamps();

                $table->index(['gym_id', 'pos_register_id', 'occurred_at'], 'pos_cash_movements_register_idx');
                $table->index(['gym_id', 'pos_register_session_id', 'occurred_at'], 'pos_cash_movements_session_idx');
            });
        }

        if (! Schema::hasTable('pos_daily_order_sequences')) {
            Schema::create('pos_daily_order_sequences', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->date('sequence_date');
                $table->unsignedInteger('last_number')->default(0);
                $table->timestamps();

                $table->unique(['gym_id', 'sequence_date'], 'pos_daily_order_sequences_gym_date_unq');
            });
        }

        if (! Schema::hasTable('pos_offline_devices')) {
            Schema::create('pos_offline_devices', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('pos_register_id')->nullable();
                $table->string('client_id', 64);
                $table->string('device_id', 64);
                $table->string('label')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->unsignedInteger('pending_outbox_count')->default(0);
                $table->string('sync_status', 24)->default('idle');
                $table->timestamps();

                $table->unique(['gym_id', 'client_id', 'device_id'], 'pos_offline_devices_client_unq');
                $table->index(['gym_id', 'pos_register_id'], 'pos_offline_devices_register_idx');
            });
        }

        if (! Schema::hasTable('pos_offline_events')) {
            Schema::create('pos_offline_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('pos_register_id')->nullable();
                $table->unsignedBigInteger('pos_offline_device_id')->nullable();
                $table->string('event_id', 64);
                $table->string('device_id', 64)->nullable();
                $table->unsignedBigInteger('sequence_no')->default(0);
                $table->string('event_type', 64);
                $table->json('payload')->nullable();
                $table->string('status', 16)->default('pending');
                $table->text('error')->nullable();
                $table->unsignedBigInteger('transaction_id')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();

                $table->unique(['gym_id', 'event_id'], 'pos_offline_events_event_unq');
                $table->index(['gym_id', 'status'], 'pos_offline_events_status_idx');
                $table->index(['gym_id', 'device_id', 'sequence_no'], 'pos_offline_events_device_idx');
            });
        }

        if (! Schema::hasTable('pos_printers')) {
            Schema::create('pos_printers', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->string('name');
                $table->string('purpose', 32)->default('receipt');
                $table->string('connection_type', 32)->default('network');
                $table->string('address')->nullable();
                $table->string('paper_size', 16)->default('80mm');
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['gym_id', 'is_active'], 'pos_printers_active_idx');
            });
        }

        if (! Schema::hasTable('pos_print_jobs')) {
            Schema::create('pos_print_jobs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('transaction_id')->nullable();
                $table->unsignedBigInteger('pos_printer_id')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->string('status', 16)->default('queued');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->json('payload')->nullable();
                $table->text('error')->nullable();
                $table->string('client_ref', 64)->nullable();
                $table->timestamps();

                $table->unique(['gym_id', 'client_ref'], 'pos_print_jobs_client_ref_unq');
                $table->index(['gym_id', 'status'], 'pos_print_jobs_status_idx');
            });
        }

        if (Schema::hasTable('transactions')) {
            Schema::table('transactions', function (Blueprint $table): void {
                if (! Schema::hasColumn('transactions', 'tip_amount')) {
                    $table->decimal('tip_amount', 10, 2)->default(0);
                }
                if (! Schema::hasColumn('transactions', 'pos_register_id')) {
                    $table->unsignedBigInteger('pos_register_id')->nullable();
                }
                if (! Schema::hasColumn('transactions', 'pos_register_session_id')) {
                    $table->unsignedBigInteger('pos_register_session_id')->nullable();
                }
                if (! Schema::hasColumn('transactions', 'client_sale_id')) {
                    $table->string('client_sale_id', 64)->nullable();
                }
                if (! Schema::hasColumn('transactions', 'is_held')) {
                    $table->boolean('is_held')->default(false);
                }
            });

            $names = array_map(
                static fn (array $index): string => (string) ($index['name'] ?? ''),
                Schema::getIndexes('transactions')
            );

            Schema::table('transactions', function (Blueprint $table) use ($names): void {
                if (! in_array('transactions_gym_client_sale_unq', $names, true)) {
                    $table->unique(['gym_id', 'client_sale_id'], 'transactions_gym_client_sale_unq');
                }
                if (! in_array('transactions_gym_held_idx', $names, true)) {
                    $table->index(['gym_id', 'is_held'], 'transactions_gym_held_idx');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_print_jobs');
        Schema::dropIfExists('pos_printers');
        Schema::dropIfExists('pos_offline_events');
        Schema::dropIfExists('pos_offline_devices');
        Schema::dropIfExists('pos_daily_order_sequences');
        Schema::dropIfExists('pos_cash_movements');
        Schema::dropIfExists('pos_register_active_sessions');
        Schema::dropIfExists('pos_register_sessions');
        Schema::dropIfExists('pos_register_users');
        Schema::dropIfExists('pos_registers');

        // The transaction columns are left in place: dropping them would lose
        // which till and which shift took money that has already been banked.
    }
};
