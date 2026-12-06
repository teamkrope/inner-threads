<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use TeamKrope\InnerThreads\Models\Attachment;
use TeamKrope\InnerThreads\Support\InstallationSchema;
use TeamKrope\InnerThreads\Tests\TestCase;

final class InstallationLifecycleTest extends TestCase
{
    public function test_purge_previews_and_then_removes_owned_data_without_rolling_back_a_later_batch(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('host-file.txt', 'Keep this');
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $this->post(self::API."/conversations/{$chat}/messages", [
            'attachments' => [UploadedFile::fake()->createWithContent('example.txt', 'Private')],
        ], ['Accept' => 'application/json'])->assertCreated();
        $attachment = Attachment::query()->firstOrFail();
        Schema::create('host_extra_table', fn (Blueprint $table) => $table->id());
        DB::table('host_extra_table')->insert(['id' => 42]);
        DB::table(InstallationSchema::ledger())->insert(['migration' => '2026_12_05_000000_host_extra_table', 'batch' => 20]);

        $this->artisan('inner-threads:doctor')->assertSuccessful();
        $this->artisan('inner-threads:purge')->expectsOutputToContain('Preview only')->assertSuccessful();
        $this->artisan('inner-threads:purge', ['--execute' => true, '--force' => true])->assertFailed();
        $this->assertDatabaseCount('tkit_messages', 1);
        Storage::disk('local')->assertExists($attachment->path);

        $this->disableMessaging();
        $this->artisan('inner-threads:purge', ['--execute' => true])->expectsConfirmation(
            'Permanently remove Inner Threads data for every workspace on this connection?', 'yes',
        )->assertSuccessful();
        foreach (InstallationSchema::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        Storage::disk('local')->assertMissing($attachment->path);
        Storage::disk('local')->assertExists('host-file.txt');
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('host_extra_table', ['id' => 42]);
        $this->assertDatabaseHas(InstallationSchema::ledger(), ['migration' => '2026_12_05_000000_host_extra_table']);
        $this->assertDatabaseCount(InstallationSchema::ledger(), 1);
        $this->artisan('inner-threads:purge', ['--execute' => true, '--force' => true])->assertSuccessful();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('tkit_messages', 0);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_purge_blocks_host_dependencies_and_retries_a_failed_storage_cleanup(): void
    {
        Storage::fake('local');
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $this->post(self::API."/conversations/{$chat}/messages", [
            'attachments' => [
                UploadedFile::fake()->createWithContent('first.txt', 'First'),
                UploadedFile::fake()->createWithContent('second.txt', 'Second'),
            ],
        ], ['Accept' => 'application/json'])->assertCreated();
        [$first, $second] = Attachment::query()->orderBy('id')->get();
        Schema::create('host_message_references', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('tkit_messages');
        });
        $this->disableMessaging();
        $apply = ['--execute' => true, '--force' => true];
        $this->artisan('inner-threads:purge', $apply)->expectsOutputToContain('Host table')->assertFailed();
        Storage::disk('local')->assertExists($first->path);
        Schema::drop('host_message_references');

        $second->update(['disk' => 'missing-disk']);
        $this->artisan('inner-threads:purge', $apply)->expectsOutputToContain('disk that is no longer configured')->assertFailed();
        $this->assertDatabaseCount('tkit_attachments', 2);
        Storage::disk('local')->assertMissing($first->path);
        $second->update(['disk' => 'local']);
        $this->artisan('inner-threads:purge', $apply)->assertSuccessful();
        Storage::disk('local')->assertMissing($second->path);
    }

    private function disableMessaging(): void
    {
        config(['inner-threads.enabled' => false]);
        app('router')->setRoutes(new \Illuminate\Routing\RouteCollection());
    }
}
