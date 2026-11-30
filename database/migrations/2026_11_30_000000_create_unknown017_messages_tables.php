<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('u017_conversations', function (Blueprint $table): void {
            $table->id();
            $table->char('workspace', 64);
            $table->string('type', 12);
            $table->string('title', 100)->nullable();
            $table->char('direct_key', 64)->nullable();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace', 'direct_key'], 'u017_conversation_direct_unique');
            $table->index(['workspace', 'last_message_id', 'id'], 'u017_conversation_order');
        });

        Schema::create('u017_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('u017_conversations')->cascadeOnDelete();
            $table->string('actor', 192);
            $table->string('role', 12)->default('member');
            $table->unsignedBigInteger('visible_after')->default(0);
            $table->unsignedBigInteger('joined_after')->default(0);
            $table->unsignedBigInteger('delivered_through')->default(0);
            $table->unsignedBigInteger('read_through')->default(0);
            $table->boolean('muted')->default(false);
            $table->timestamps();
            $table->unique(['conversation_id', 'actor'], 'u017_membership_unique');
            $table->index(['actor', 'conversation_id'], 'u017_membership_actor');
        });

        Schema::create('u017_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('u017_conversations')->cascadeOnDelete();
            $table->string('sender', 192);
            $table->uuid('client_id')->nullable();
            $table->longText('body')->nullable();
            $table->boolean('encrypted')->default(false);
            $table->foreignId('reply_to_id')->nullable()->constrained('u017_messages')->nullOnDelete();
            $table->json('mentions')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'id'], 'u017_message_history');
            $table->unique(['conversation_id', 'sender', 'client_id'], 'u017_message_idempotency');
        });

        Schema::create('u017_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('u017_messages')->cascadeOnDelete();
            $table->string('disk', 80);
            $table->string('path', 512);
            $table->string('name', 180);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('bytes');
        });

        Schema::create('u017_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('u017_messages')->cascadeOnDelete();
            $table->string('actor', 192);
            $table->string('emoji', 64);
            $table->unique(['message_id', 'actor'], 'u017_reaction_unique');
        });

        Schema::create('u017_hidden_messages', function (Blueprint $table): void {
            $table->foreignId('message_id')->constrained('u017_messages')->cascadeOnDelete();
            $table->string('actor', 192);
            $table->primary(['message_id', 'actor'], 'u017_hidden_message_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('u017_hidden_messages');
        Schema::dropIfExists('u017_reactions');
        Schema::dropIfExists('u017_attachments');
        Schema::dropIfExists('u017_messages');
        Schema::dropIfExists('u017_memberships');
        Schema::dropIfExists('u017_conversations');
    }
};
