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
        Schema::table('email_logs', function (Blueprint $table): void {
            $table->string('sender_email')->nullable();
            $table->string('sender_name')->nullable();
            $table->string('recipient_type', 20)->nullable(); // to, cc, bcc, envelope
            $table->string('source_type', 40)->nullable(); // mailable, notification, relay, raw
            $table->string('source_class')->nullable();
            $table->string('mailer', 80)->nullable();
            $table->string('message_id')->nullable();

            $table->index('sender_email');
            $table->index(['source_type', 'created_at']);
            $table->index(['email_type', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('email_logs', function (Blueprint $table): void {
            $table->dropIndex('email_logs_sender_email_index');
            $table->dropIndex('email_logs_source_type_created_at_index');
            $table->dropIndex('email_logs_email_type_created_at_index');

            $table->dropColumn([
                'sender_email',
                'sender_name',
                'recipient_type',
                'source_type',
                'source_class',
                'mailer',
                'message_id',
            ]);
        });
    }
};
