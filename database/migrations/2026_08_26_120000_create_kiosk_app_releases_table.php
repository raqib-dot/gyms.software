<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Builds of the Android kiosk wrapper app, one row per terminal type per
 * version. Software admins upload the APKs here; gym owners download the
 * newest published build for each terminal type from their Downloads page.
 *
 * Only the admin node stores the files — client nodes read the list over the
 * internal cluster API — but the migration runs everywhere so the schema stays
 * identical across the cluster.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kiosk_app_releases')) {
            return;
        }

        Schema::create('kiosk_app_releases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // Terminal type the build pairs as: check_in, check_out,
            // registration, classes, pos (App\Models\KioskLink types).
            $table->string('terminal_type', 32);
            // Reads back as the tablet shows it, e.g. "1.4.0".
            $table->string('version_name', 40);
            // Android's own upgrade counter — higher wins.
            $table->unsignedInteger('version_code');
            // Path on the admin node's private disk.
            $table->string('file_path');
            $table->string('file_name');
            $table->unsignedBigInteger('file_size');
            $table->string('file_hash', 64);
            $table->text('release_notes')->nullable();
            // Lowest Android version that can install the build, e.g. "5.0".
            $table->string('min_android_version', 20)->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['terminal_type', 'version_code']);
            $table->index(['terminal_type', 'is_published', 'version_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_app_releases');
    }
};
