<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Tests\TestCase;

final class RenameUpgradeTest extends TestCase
{
    public function test_existing_encrypted_history_survives_the_table_rename_and_rollback(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $chat = $this->direct($amina, $bilal);
        $message = $this->send($chat, 'Keep this encrypted message');
        $stored = Message::query()->findOrFail($message)->body;

        // Put the populated database in the layout used by the placeholder package.
        foreach (['conversations', 'memberships', 'messages', 'attachments', 'reactions', 'hidden_messages'] as $table) {
            Schema::rename('inner_threads_'.$table, 'u017_'.$table);
        }
        DB::table('migrations')
            ->where('migration', '2026_11_30_000000_create_inner_threads_tables')
            ->update(['migration' => '2026_11_30_000000_create_unknown017_messages_tables']);

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('u017_messages'));
        $this->assertDatabaseHas('inner_threads_messages', ['id' => $message, 'body' => $stored, 'encrypted' => true]);
        $this->actingAs($bilal)->getJson(self::API."/conversations/{$chat}/messages")->assertOk()
            ->assertJsonPath('messages.0.text', 'Keep this encrypted message');

        $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('inner_threads_messages'));
        $this->assertDatabaseHas('u017_messages', ['id' => $message, 'body' => $stored, 'encrypted' => true]);
    }
}
