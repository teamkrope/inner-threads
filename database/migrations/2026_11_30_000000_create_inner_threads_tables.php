<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_MIGRATION = '2026_11_30_000000_create_unknown017_messages_tables';

    private const TABLES = ['conversations', 'memberships', 'messages', 'attachments', 'reactions', 'hidden_messages'];

    public function up(): void
    {
        if ($this->hasLegacyMigration()) {
            $this->renameTables('u017_', 'inner_threads_');

            return;
        }

        foreach (self::TABLES as $table) {
            if (Schema::hasTable('u017_'.$table)) {
                throw new RuntimeException('Legacy Inner Threads tables exist without their migration record. Restore the migration record before upgrading.');
            }
        }

        Schema::create('inner_threads_conversations', function (Blueprint $table): void {
            $table->id();
            $table->char('workspace', 64);
            $table->string('type', 12);
            $table->string('title', 100)->nullable();
            $table->char('direct_key', 64)->nullable();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace', 'direct_key'], 'inner_threads_conversation_direct_unique');
            $table->index(['workspace', 'last_message_id', 'id'], 'inner_threads_conversation_order');
        });

        Schema::create('inner_threads_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('inner_threads_conversations')->cascadeOnDelete();
            $table->string('actor', 192);
            $table->string('role', 12)->default('member');
            $table->unsignedBigInteger('visible_after')->default(0);
            $table->unsignedBigInteger('joined_after')->default(0);
            $table->unsignedBigInteger('delivered_through')->default(0);
            $table->unsignedBigInteger('read_through')->default(0);
            $table->boolean('muted')->default(false);
            $table->timestamps();
            $table->unique(['conversation_id', 'actor'], 'inner_threads_membership_unique');
            $table->index(['actor', 'conversation_id'], 'inner_threads_membership_actor');
        });

        Schema::create('inner_threads_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('inner_threads_conversations')->cascadeOnDelete();
            $table->string('sender', 192);
            $table->uuid('client_id')->nullable();
            $table->longText('body')->nullable();
            $table->boolean('encrypted')->default(false);
            $table->foreignId('reply_to_id')->nullable()->constrained('inner_threads_messages')->nullOnDelete();
            $table->json('mentions')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'id'], 'inner_threads_message_history');
            $table->unique(['conversation_id', 'sender', 'client_id'], 'inner_threads_message_idempotency');
        });

        Schema::create('inner_threads_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('inner_threads_messages')->cascadeOnDelete();
            $table->string('disk', 80);
            $table->string('path', 512);
            $table->string('name', 180);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('bytes');
        });

        Schema::create('inner_threads_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('inner_threads_messages')->cascadeOnDelete();
            $table->string('actor', 192);
            $table->string('emoji', 64);
            $table->unique(['message_id', 'actor'], 'inner_threads_reaction_unique');
        });

        Schema::create('inner_threads_hidden_messages', function (Blueprint $table): void {
            $table->foreignId('message_id')->constrained('inner_threads_messages')->cascadeOnDelete();
            $table->string('actor', 192);
            $table->primary(['message_id', 'actor'], 'inner_threads_hidden_message_unique');
        });
    }

    public function down(): void
    {
        if ($this->hasLegacyMigration()) {
            $this->renameTables('inner_threads_', 'u017_');

            return;
        }

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists('inner_threads_'.$table);
        }
    }

    private function hasLegacyMigration(): bool
    {
        $settings = config('database.migrations', 'migrations');
        $ledger = is_array($settings) ? $settings['table'] : $settings;

        return Schema::hasTable($ledger)
            && DB::table($ledger)->where('migration', self::LEGACY_MIGRATION)->exists();
    }

    private function renameTables(string $from, string $to): void
    {
        $pending = [];
        foreach (self::TABLES as $table) {
            $source = $from.$table;
            $target = $to.$table;
            $sourceExists = Schema::hasTable($source);
            $targetExists = Schema::hasTable($target);

            if ($sourceExists === $targetExists) {
                throw new RuntimeException("Expected exactly one of {$source} and {$target} during the Inner Threads migration.");
            }

            if ($sourceExists) {
                $pending[$source] = $target;
            }
        }

        foreach ($pending as $source => $target) {
            Schema::rename($source, $target);
        }
    }
};
