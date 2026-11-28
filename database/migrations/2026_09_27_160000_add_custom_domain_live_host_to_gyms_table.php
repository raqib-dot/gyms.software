<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The custom domain a gym's pages have been served on over HTTPS. Until a
 * gym's custom domain matches it, the working platform subdomain is not
 * redirected there (see CanonicalHostRedirect), because an admin saves the
 * domain days before the owner's DNS and certificate are ready.
 *
 * Starts empty on purpose: a live domain fills it on its first HTTPS visit,
 * while a domain that is still being set up must not be treated as live.
 * Each node keeps its own, so after this runs a node serves the subdomain on
 * its own until the scheduled custom-domains:confirm-live (every five
 * minutes) opens each custom domain once. Run that command straight after
 * migrating to skip the wait. Gym clears the column whenever the domain
 * changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gyms') || Schema::hasColumn('gyms', 'custom_domain_live_host')) {
            return;
        }

        Schema::table('gyms', function (Blueprint $table): void {
            $column = $table->string('custom_domain_live_host', 253)->nullable();

            if (Schema::hasColumn('gyms', 'custom_domain_hostname_id')) {
                $column->after('custom_domain_hostname_id');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('gyms') && Schema::hasColumn('gyms', 'custom_domain_live_host')) {
            Schema::table('gyms', function (Blueprint $table): void {
                $table->dropColumn('custom_domain_live_host');
            });
        }
    }
};
