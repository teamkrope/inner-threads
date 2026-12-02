<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Tests\TestCase;

final class RenameUpgradeTest extends TestCase
{
    private const TABLES = ['conversations', 'memberships', 'messages', 'attachments', 'reactions', 'hidden_messages'];

    private const INITIAL = '2026_11_30_000000_create_inner_threads_tables';

    private const PREFIX = '2026_12_01_000000_use_tkit_prefix_for_inner_threads_tables';

    public function test_prefix_migration_can_upgrade_and_restore_an_existing_inner_threads_install(): void
    {
        [$bilal, $chat, $message, $stored] = $this->encryptedHistory();
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable('tkit_'.$table));
            $this->assertFalse(Schema::hasTable('inner_threads_'.$table));
        }

        $this->rollbackFrom(self::PREFIX);
        $this->assertDatabaseHas('inner_threads_messages', ['id' => $message, 'body' => $stored, 'encrypted' => true]);
        $this->assertFalse(Schema::hasTable('tkit_messages'));
        $this->assertFalse(Schema::hasTable('tkit_starred_messages'));
        $this->assertFalse(Schema::hasColumn('inner_threads_memberships', 'archived'));

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->assertDatabaseHas('tkit_messages', ['id' => $message, 'body' => $stored, 'encrypted' => true]);
        $this->assertFalse(Schema::hasTable('inner_threads_messages'));
        $this->assertDatabaseHas('tkit_memberships', ['conversation_id' => $chat, 'archived' => false]);
        $this->actingAs($bilal)->getJson(self::API."/conversations/{$chat}/messages")->assertOk()
            ->assertJsonPath('messages.0.text', 'Keep this encrypted message');
    }

    public function test_the_original_placeholder_install_upgrades_to_tkit_and_can_rollback(): void
    {
        [$bilal, $chat, $message, $stored] = $this->encryptedHistory();
        $this->rollbackFrom(self::PREFIX);

        foreach (self::TABLES as $table) {
            Schema::rename('inner_threads_'.$table, 'u017_'.$table);
        }
        DB::table('migrations')
            ->where('migration', self::INITIAL)
            ->update(['migration' => '2026_11_30_000000_create_unknown017_messages_tables']);

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('u017_messages'));
        $this->assertFalse(Schema::hasTable('inner_threads_messages'));
        $this->assertDatabaseHas('tkit_messages', ['id' => $message, 'body' => $stored, 'encrypted' => true]);
        $this->actingAs($bilal)->getJson(self::API."/conversations/{$chat}/messages")->assertOk()
            ->assertJsonPath('messages.0.text', 'Keep this encrypted message');

        $this->rollbackFrom(self::INITIAL);
        $this->assertFalse(Schema::hasTable('tkit_messages'));
        $this->assertFalse(Schema::hasTable('inner_threads_messages'));
        $this->assertDatabaseHas('u017_messages', ['id' => $message, 'body' => $stored, 'encrypted' => true]);
    }

    private function rollbackFrom(string $migration): void
    {
        $steps = DB::table('migrations')->where('migration', '>=', $migration)->count();
        $this->artisan('migrate:rollback', ['--step' => $steps, '--force' => true])->assertExitCode(0);
    }

    private function encryptedHistory(): array
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $chat = $this->direct($amina, $bilal);
        $message = $this->send($chat, 'Keep this encrypted message');

        return [$bilal, $chat, $message, Message::query()->findOrFail($message)->body];
    }
}
