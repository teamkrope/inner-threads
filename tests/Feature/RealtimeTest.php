<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use TeamKrope\InnerThreads\Events\ConversationChanged;
use TeamKrope\InnerThreads\Support\Realtime;
use TeamKrope\InnerThreads\Tests\TestCase;

final class RealtimeTest extends TestCase
{
    public function test_private_channel_authentication_and_signal_audience(): void
    {
        config([
            'inner-threads.realtime.enabled' => true,
            'broadcasting.default' => 'redis',
            'broadcasting.connections.redis' => ['driver' => 'redis', 'connection' => 'default'],
        ]);
        // Redis channel authorization runs in the broadcaster without a Redis connection.
        Realtime::register();
        $endpoint = '/_test/broadcasting/auth';
        Route::post($endpoint, [BroadcastController::class, 'authenticate'])->middleware('web');
        $a = $this->user('Amina');
        $b = $this->user('Bilal');
        $outsider = $this->user('Outsider');
        $channel = function ($user): string {
            return 'private-'.$this->actingAs($user)->getJson(self::API.'/bootstrap')
                ->assertOk()->json('realtime.channel');
        };
        $amina = $channel($a);
        $bilal = $channel($b);
        $outside = $channel($outsider);

        $this->actingAs($a)->postJson($endpoint, ['channel_name' => $amina])->assertOk();
        $this->postJson($endpoint, ['channel_name' => $bilal])->assertForbidden();
        $this->actingAs($b)->postJson($endpoint, ['channel_name' => $bilal])->assertOk();
        $this->postJson($endpoint, ['channel_name' => $outside])->assertForbidden();

        Event::fake([ConversationChanged::class]);
        $chat = $this->direct($a, $b);
        $message = $this->send($chat, 'Confidential broadcast test');
        Event::assertDispatched(ConversationChanged::class, function (ConversationChanged $event) use ($chat, $message, $amina, $bilal): bool {
            $this->assertEqualsCanonicalizing([$amina, $bilal], array_map(fn ($channel) => $channel->name, $event->broadcastOn()));
            $this->assertSame(['conversation_id' => $chat, 'kind' => 'message', 'message_id' => $message], $event->broadcastWith());

            return true;
        });
    }
}
