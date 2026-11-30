<?php

declare(strict_types=1);

namespace Unknown017\Messages\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Unknown017\Messages\MessagesServiceProvider;

abstract class TestCase extends Orchestra
{
    use DatabaseMigrations;

    protected const API = '/messages/api/v1';

    protected function getPackageProviders($app): array
    {
        return [MessagesServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('K', 32)),
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'auth.providers.users.model' => DemoUser::class,
            'unknown017-messages.users.active_column' => 'active',
            'unknown017-messages.routing.read_throttle' => null,
            'unknown017-messages.routing.write_throttle' => null,
            'unknown017-messages.routing.send_throttle' => null,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('team')->default('alpha');
            $table->boolean('active')->default(true);
        });
    }

    protected function user(string $name, array $attributes = []): DemoUser
    {
        return DemoUser::query()->create(['name' => $name, ...$attributes])->refresh();
    }

    protected function direct(DemoUser $from, DemoUser $to): int
    {
        return $this->actingAs($from)->postJson(self::API.'/conversations/direct', ['user_id' => (string) $to->id])
            ->assertOk()->json('conversation.id');
    }

    protected function send(int $chat, string $text, array $extra = []): int
    {
        return $this->postJson(self::API."/conversations/{$chat}/messages", ['text' => $text, ...$extra])
            ->assertCreated()->json('message.id');
    }
}

final class DemoUser extends User
{
    public $timestamps = false;
    protected $table = 'users';
    protected $guarded = [];
}
