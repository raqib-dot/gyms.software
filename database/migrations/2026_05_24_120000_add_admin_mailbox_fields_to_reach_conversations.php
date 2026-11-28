<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('reach_conversations')) {
            Schema::table('reach_conversations', function (Blueprint $table): void {
                if (! Schema::hasColumn('reach_conversations', 'customer_id')) {
                    $table->unsignedBigInteger('customer_id')->nullable()->after('scope')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'folder')) {
                    $table->string('folder', 40)->default('inbox')->after('preview')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'status')) {
                    $table->string('status', 32)->default('open')->after('folder')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'priority')) {
                    $table->string('priority', 24)->default('medium')->after('status')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'category')) {
                    $table->string('category')->nullable()->after('priority');
                }

                if (! Schema::hasColumn('reach_conversations', 'assigned_to')) {
                    $table->unsignedBigInteger('assigned_to')->nullable()->after('category')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'is_read')) {
                    $table->boolean('is_read')->default(false)->after('assigned_to')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'is_starred')) {
                    $table->boolean('is_starred')->default(false)->after('is_read')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'is_snoozed')) {
                    $table->boolean('is_snoozed')->default(false)->after('is_starred')->index();
                }

                if (! Schema::hasColumn('reach_conversations', 'snoozed_until')) {
                    $table->timestamp('snoozed_until')->nullable()->after('is_snoozed');
                }

                if (! Schema::hasColumn('reach_conversations', 'sla_due_at')) {
                    $table->timestamp('sla_due_at')->nullable()->after('snoozed_until');
                }

                if (! Schema::hasColumn('reach_conversations', 'first_response_at')) {
                    $table->timestamp('first_response_at')->nullable()->after('sla_due_at');
                }

                if (! Schema::hasColumn('reach_conversations', 'deleted_at')) {
                    $table->softDeletes()->after('updated_at');
                }
            });
        }

        if (! Schema::hasTable('conversation_folders')) {
            Schema::create('conversation_folders', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('slug')->unique();
                $table->string('type', 40)->default('custom');
                $table->string('color', 40)->nullable();
                $table->text('description')->nullable();
                $table->json('rule')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['type', 'name']);
            });
        }

        if (! Schema::hasTable('conversation_folder_conversation')) {
            Schema::create('conversation_folder_conversation', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('conversation_id');
                $table->unsignedBigInteger('folder_id');
                $table->timestamps();

                $table->unique(['conversation_id', 'folder_id'], 'conv_folder_conversation_unique');
                $table->foreign('conversation_id', 'conv_folder_conversation_fk')
                    ->references('id')
                    ->on('reach_conversations')
                    ->cascadeOnDelete();
                $table->foreign('folder_id', 'conv_folder_folder_fk')
                    ->references('id')
                    ->on('conversation_folders')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_folder_conversation');
        Schema::dropIfExists('conversation_folders');

        if (Schema::hasTable('reach_conversations')) {
            Schema::table('reach_conversations', function (Blueprint $table): void {
                foreach ([
                    'customer_id',
                    'folder',
                    'status',
                    'priority',
                    'category',
                    'assigned_to',
                    'is_read',
                    'is_starred',
                    'is_snoozed',
                    'snoozed_until',
                    'sla_due_at',
                    'first_response_at',
                    'deleted_at',
                ] as $column) {
                    if (Schema::hasColumn('reach_conversations', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
