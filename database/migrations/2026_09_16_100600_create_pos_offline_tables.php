<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The offline outbox.
 *
 * A till that loses the network keeps serving: it writes each thing it did
 * into a queue on the device and flushes the queue when it is back. Every
 * queued item carries an event_id the device generated, and the unique index
 * on (gym_id, event_id) is the whole safety story — a flush that is sent twice
 * because the reply was lost acks the second copy as a duplicate instead of
 * ringing the sale up again.
 *
 * pos_offline_devices is the roster behind that: which tablets a gym has, when
 * each was last heard from and how much it is still holding.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_offline_devices')) {
            Schema::create('pos_offline_devices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
                $table->foreignId('pos_register_id')->nullable()->constrained('pos_registers')->nullOnDelete();

                // client_id survives a reinstall; device_id identifies the tab.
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
                $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
                $table->foreignId('pos_register_id')->nullable()->constrained('pos_registers')->nullOnDelete();
                $table->foreignId('pos_offline_device_id')->nullable()->constrained('pos_offline_devices')->nullOnDelete();

                // Generated on the device. Replayed flushes match on this.
                $table->string('event_id', 64);
                $table->string('device_id', 64)->nullable();
                $table->unsignedBigInteger('sequence_no')->default(0);
                $table->string('event_type', 64);

                $table->json('payload')->nullable();

                // pending | applied | duplicate | conflict | error
                $table->string('status', 16)->default('pending');
                $table->text('error')->nullable();

                // What the event produced, when it produced anything.
                $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->timestamp('processed_at')->nullable();

                $table->timestamps();

                $table->unique(['gym_id', 'event_id'], 'pos_offline_events_event_unq');
                $table->index(['gym_id', 'status'], 'pos_offline_events_status_idx');
                $table->index(['gym_id', 'device_id', 'sequence_no'], 'pos_offline_events_device_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_offline_events');
        Schema::dropIfExists('pos_offline_devices');
    }
};
