<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Receipt printers a gym has told us about, and the queue of receipts waiting
 * to come out of one.
 *
 * Receipts only. Kitchen tickets and label rolls belong to a restaurant till,
 * not a gym one, so there is no `purpose` beyond 'receipt' and no label
 * driver.
 *
 * The unique (gym_id, client_ref) index is the anti-double-print guard: the
 * till names each job itself, so a job sent twice after a dropped reply lands
 * once. A reprint the cashier asked for deliberately carries a fresh
 * client_ref, because a second piece of paper is the point.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_printers')) {
            Schema::create('pos_printers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('gym_id')->constrained()->cascadeOnDelete();

                $table->string('name');
                $table->string('purpose', 32)->default('receipt');
                // network | bluetooth | usb | browser | android_system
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
                $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
                $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('pos_printer_id')->nullable()->constrained('pos_printers')->nullOnDelete();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

                // queued | printing | printed | failed | cancelled
                $table->string('status', 16)->default('queued');
                $table->unsignedTinyInteger('attempts')->default(0);

                $table->json('payload')->nullable();
                $table->text('error')->nullable();

                // Named by the till so a resend does not print twice.
                $table->string('client_ref', 64)->nullable();

                $table->timestamps();

                $table->unique(['gym_id', 'client_ref'], 'pos_print_jobs_client_ref_unq');
                $table->index(['gym_id', 'status'], 'pos_print_jobs_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_print_jobs');
        Schema::dropIfExists('pos_printers');
    }
};
