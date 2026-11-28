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
        Schema::create('webauthn_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('credential_id', 512)->unique(); // base64url encoded credential ID
            $table->text('public_key'); // PEM or base64 encoded public key
            $table->unsignedInteger('counter')->default(0); // signature counter for replay protection
            $table->json('transports')->nullable(); // ['internal', 'usb', 'nfc', 'ble']
            $table->text('attestation_object')->nullable(); // For audit/verification
            $table->string('authenticator_type', 50)->default('platform'); // 'platform' or 'cross-platform'
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            
            $table->index('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webauthn_credentials');
    }
};
