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
        // The full sent MIME message, kept so Mail History can resend it. One row
        // is shared by every recipient row of the same send.
        Schema::create('email_log_contents', function (Blueprint $table): void {
            $table->id();
            $table->longText('raw_mime'); // gzip-compressed, base64-encoded
            $table->unsignedInteger('size_bytes');
            $table->timestamps();

            $table->index('created_at');
        });

        Schema::table('email_logs', function (Blueprint $table): void {
            $table->foreignId('email_log_content_id')
                ->nullable()
                ->after('message_id')
                ->constrained('email_log_contents')
                ->nullOnDelete();
            $table->foreignId('resent_from_id')
                ->nullable()
                ->after('email_log_content_id')
                ->constrained('email_logs')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('email_logs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('resent_from_id');
            $table->dropConstrainedForeignId('email_log_content_id');
        });

        Schema::dropIfExists('email_log_contents');
    }
};
