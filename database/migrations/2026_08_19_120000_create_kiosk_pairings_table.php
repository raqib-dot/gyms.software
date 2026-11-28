<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kiosk pairing codes. A kiosk app that has not been set up yet asks the
 * platform (gyms.software) for a three-word key and shows it on screen; staff
 * type that key into their gym's Terminals page, which hands the platform the
 * kiosk's entry URL and secret. The kiosk polls until it is claimed and then
 * connects itself. The table only needs to exist on the admin node, but the
 * migration runs everywhere so client nodes stay schema-identical.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kiosk_pairings')) {
            return;
        }

        Schema::create('kiosk_pairings', function (Blueprint $table) {
            $table->id();
            // The three words, lower-case, hyphen-joined: "amber-tiger-lamp".
            $table->string('code', 64)->unique();
            // Only the kiosk that requested the code may poll it.
            $table->string('poll_token_hash', 64);
            // The app flavour asking to be linked (check_in, check_out, ...).
            $table->string('kiosk_type', 32);
            $table->json('device')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedBigInteger('gym_id')->nullable()->index();
            $table->string('gym_uuid', 36)->nullable();
            $table->unsignedBigInteger('kiosk_link_id')->nullable();
            // Entry URL + kiosk secret handed to the kiosk once, encrypted at rest.
            $table->text('payload_encrypted')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_pairings');
    }
};
