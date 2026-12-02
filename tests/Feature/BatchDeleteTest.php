<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use TeamKrope\InnerThreads\Events\ConversationChanged;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Tests\TestCase;

final class BatchDeleteTest extends TestCase
{
    public function test_everyone_delete_is_atomic_and_enforces_60_hours_at_the_boundary(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00 UTC'));
        config(['inner-threads.messages.delete_window_minutes' => 7200]);
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $chat = $this->direct($amina, $bilal);
        $recent = $this->send($chat, 'Recent');
        $boundary = $this->send($chat, 'Exactly sixty hours');
        $older = $this->send($chat, 'One second over');
        $this->actingAs($bilal);
        $incoming = $this->send($chat, 'From somebody else');
        Message::query()->whereKey($boundary)->update(['created_at' => now()->subHours(60)]);
        Message::query()->whereKey($older)->update(['created_at' => now()->subHours(60)->subSecond()]);
        $this->actingAs($amina);
        $path = self::API."/conversations/{$chat}/messages";

        $this->getJson("{$path}/{$boundary}")->assertOk()->assertJsonPath('message.can_delete_for_all', true)
            ->assertJsonPath('message.delete_for_all_until', now()->toISOString());
        $this->getJson("{$path}/{$older}")->assertOk()->assertJsonPath('message.can_delete_for_all', false);

        foreach ([$older, $incoming] as $blocked) {
            $this->deleteJson($path, ['scope' => 'everyone', 'message_ids' => [$recent, $blocked]])->assertForbidden();
            $this->assertDatabaseHas('tkit_messages', ['id' => $recent, 'deleted_at' => null]);
        }
        config(['inner-threads.realtime.enabled' => true]);
        Event::fake([ConversationChanged::class]);
        $request = ['scope' => 'everyone', 'message_ids' => [$recent, $boundary]];
        $this->deleteJson($path, $request)->assertNoContent();
        $this->deleteJson($path, $request)->assertNoContent();
        Event::assertDispatched(ConversationChanged::class, fn (ConversationChanged $event): bool =>
            $event->broadcastWith()['message_ids'] === [$recent, $boundary]);
        Event::assertDispatchedTimes(ConversationChanged::class, 1);

        $this->actingAs($bilal)->getJson("{$path}/{$recent}")->assertOk()
            ->assertJsonPath('message.text', null)->assertJsonPath('message.delete_for_all_until', null);
        $this->getJson("{$path}/{$boundary}")->assertOk()->assertJsonPath('message.text', null);
        $this->getJson("{$path}/{$older}")->assertOk()->assertJsonPath('message.text', 'One second over');
    }

    public function test_private_batch_delete_retries_without_hiding_anything_for_other_users(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $chat = $this->direct($amina, $bilal);
        $first = $this->send($chat, 'First');
        $this->actingAs($bilal);
        $second = $this->send($chat, 'Second');
        $elsewhere = $this->direct($amina, $this->user('Cara'));
        $foreign = $this->send($elsewhere, 'Different conversation');
        $path = self::API."/conversations/{$chat}/messages";

        $this->deleteJson($path, ['scope' => 'me', 'message_ids' => [$first, $foreign]])->assertNotFound();
        $this->getJson("{$path}/{$first}")->assertOk();
        $this->deleteJson($path, ['scope' => 'me', 'message_ids' => [$first, (string) $first]])->assertUnprocessable();
        $request = ['scope' => 'me', 'message_ids' => [$first, $second]];
        $this->deleteJson($path, $request)->assertNoContent();
        $this->deleteJson($path, $request)->assertNoContent();
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'messages');
        $this->actingAs($bilal)->getJson($path)->assertOk()->assertJsonCount(2, 'messages');
    }
}
