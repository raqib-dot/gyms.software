<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reach_conversations')) {
            Schema::create('reach_conversations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('gym_id')->nullable();
                $table->uuid('uuid')->unique();
                $table->string('scope', 24)->default('gym');
                $table->string('inbound_mode', 32)->nullable();
                $table->string('inbound_domain')->nullable();
                $table->string('recipient_email')->nullable();
                $table->string('alias_local_part')->nullable()->unique();
                $table->string('external_email')->nullable();
                $table->string('external_name')->nullable();
                $table->string('subject')->nullable();
                $table->string('preview')->nullable();
                $table->unsignedInteger('unread_count')->default(0);
                $table->boolean('has_events')->default(false);
                $table->boolean('is_open')->default(true);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamp('last_message_at')->nullable();
                $table->timestamp('last_event_at')->nullable();
                $table->timestamp('last_inbound_at')->nullable();
                $table->timestamps();

                $table->index(['gym_id', 'scope']);
                $table->index(['gym_id', 'external_email']);
                $table->index(['scope', 'last_message_at']);
                $table->index(['scope', 'last_event_at']);
                $table->index(['recipient_email']);
            });
        }

        if (! Schema::hasTable('reach_conversation_messages')) {
            Schema::create('reach_conversation_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('gym_id')->nullable();
                $table->unsignedBigInteger('reach_conversation_id');
                $table->uuid('uuid')->unique();
                $table->string('direction', 24);
                $table->string('kind', 24)->default('message');
                $table->string('event_type', 80)->nullable();
                $table->string('from_email')->nullable();
                $table->string('from_name')->nullable();
                $table->json('to_addresses')->nullable();
                $table->json('cc_addresses')->nullable();
                $table->json('bcc_addresses')->nullable();
                $table->json('reply_to_addresses')->nullable();
                $table->string('subject')->nullable();
                $table->longText('text_body')->nullable();
                $table->longText('html_body')->nullable();
                $table->string('provider_message_id')->nullable();
                $table->string('message_id_header')->nullable();
                $table->text('in_reply_to_header')->nullable();
                $table->text('references_header')->nullable();
                $table->json('metadata')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamp('occurred_at')->nullable();
                $table->timestamps();

                $table->foreign('reach_conversation_id', 'tenant_reach_conv_msg_conversation_fk')
                    ->references('id')
                    ->on('reach_conversations')
                    ->cascadeOnDelete();

                $table->index(['gym_id', 'reach_conversation_id'], 'tenant_reach_conv_msg_gym_conversation_idx');
                $table->index(['reach_conversation_id', 'kind']);
                // Named, like its twin in database/migrations: the generated
                // name for these two columns on this table is 67 characters
                // and MySQL stops at 64, so provisioning a tenant died here.
                $table->index(['reach_conversation_id', 'occurred_at'], 'tenant_reach_conv_msg_occurred_idx');
                $table->index(['provider_message_id']);
                $table->index(['message_id_header']);
            });
        }

        if (! Schema::hasTable('reach_conversation_attachments')) {
            Schema::create('reach_conversation_attachments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('gym_id')->nullable();
                $table->unsignedBigInteger('reach_conversation_message_id');
                $table->uuid('uuid')->unique();
                $table->string('disk', 80);
                $table->string('path');
                $table->string('filename');
                $table->string('mime_type', 150)->nullable();
                $table->unsignedBigInteger('size')->default(0);
                $table->string('content_id')->nullable();
                $table->string('disposition', 24)->nullable();
                $table->boolean('is_inline')->default(false);
                $table->timestamps();

                $table->foreign('reach_conversation_message_id', 'tenant_reach_conv_attachment_message_fk')
                    ->references('id')
                    ->on('reach_conversation_messages')
                    ->cascadeOnDelete();

                $table->index(['gym_id', 'reach_conversation_message_id'], 'tenant_reach_conv_attachment_gym_message_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reach_conversation_attachments');
        Schema::dropIfExists('reach_conversation_messages');
        Schema::dropIfExists('reach_conversations');
    }
};
