<?php

use App\Services\ReachConversationMailboxService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('conversation_folders')) {
            return;
        }

        Schema::table('conversation_folders', function (Blueprint $table): void {
            if (! Schema::hasColumn('conversation_folders', 'scope')) {
                $table->string('scope', 24)
                    ->default(ReachConversationMailboxService::SCOPE_PLATFORM)
                    ->after('slug')
                    ->index();
            }

            if (! Schema::hasColumn('conversation_folders', 'gym_id')) {
                $table->unsignedBigInteger('gym_id')->nullable()->after('scope')->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('conversation_folders')) {
            return;
        }

        Schema::table('conversation_folders', function (Blueprint $table): void {
            if (Schema::hasColumn('conversation_folders', 'gym_id')) {
                $table->dropColumn('gym_id');
            }

            if (Schema::hasColumn('conversation_folders', 'scope')) {
                $table->dropColumn('scope');
            }
        });
    }
};
