<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->string('mailcast_workspace_id')->nullable()->after('stripe_subscription_id');
            $table->string('mailcast_workspace_slug')->nullable()->after('mailcast_workspace_id');
            $table->text('mailcast_workspace_api_token_encrypted')->nullable()->after('mailcast_workspace_slug');
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropColumn([
                'mailcast_workspace_id',
                'mailcast_workspace_slug',
                'mailcast_workspace_api_token_encrypted',
            ]);
        });
    }
};
