<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The thread under an enquiry: the visitor's opening message, every staff reply
 * that was emailed back to them, and staff-only internal notes.
 *
 * user_id is null for the opening message because the sender has no account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enquiry_messages')) {
            return;
        }

        Schema::create('enquiry_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('enquiry_id')->constrained('enquiries')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->boolean('is_staff_reply')->default(false);
            $table->boolean('is_internal_note')->default(false);
            $table->timestamps();

            $table->index(['enquiry_id', 'created_at']);
            $table->index(['is_staff_reply', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_messages');
    }
};
