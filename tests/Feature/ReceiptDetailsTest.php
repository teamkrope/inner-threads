<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Tests\TestCase;

final class ReceiptDetailsTest extends TestCase
{
    public function test_receipt_details_preserve_the_actual_advancement_times_and_author_scope(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $outsider = $this->user('Outsider');
        $chat = $this->direct($amina, $bilal);
        $old = $this->send($chat, 'Before the receipts upgrade');
        $current = $this->send($chat, 'After the receipts upgrade');
        $conversation = self::API."/conversations/{$chat}";
        $details = fn (int $message): string => "{$conversation}/messages/{$message}/receipts";

        DB::table('tkit_memberships')->where('conversation_id', $chat)
            ->where('actor', Context::encode((string) $bilal->id))
            ->update(['read_through' => $old, 'delivered_through' => $old]);

        $deliveredAt = now()->startOfSecond()->addMinute();
        $readAt = $deliveredAt->copy()->addMinutes(2);
        $this->travelTo($deliveredAt);
        $this->actingAs($bilal)->putJson($conversation.'/receipt', ['delivered_through' => $current])->assertOk();
        $this->travelTo($readAt);
        $this->putJson($conversation.'/receipt', ['read_through' => $current])->assertOk();
        $this->putJson($conversation.'/receipt', ['read_through' => $current])->assertOk();
        $this->assertDatabaseCount('tkit_receipt_events', 2);

        $this->getJson($details($current))->assertNotFound();
        $this->actingAs($outsider)->getJson($details($current))->assertNotFound();
        $this->actingAs($amina)->getJson($details($current))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('delivered.0.name', 'Bilal')
            ->assertJsonPath('delivered.0.recorded_at', $deliveredAt->toISOString())
            ->assertJsonPath('read.0.recorded_at', $readAt->toISOString());
        $this->getJson($details($old))->assertOk()
            ->assertJsonPath('read.0.name', 'Bilal')
            ->assertJsonPath('read.0.recorded_at', null);
        $this->travelBack();
    }

    public function test_inbox_delivery_acknowledges_incoming_messages_without_reading_them(): void
    {
        config(['inner-threads.messages.inbox_page_size' => 1]);
        $recipient = $this->user('Recipient');
        $sender = $this->user('Sender');
        $other = $this->user('Other sender');
        $active = $this->direct($sender, $recipient);
        $second = $this->direct($other, $recipient);
        $private = $this->direct($sender, $other);
        $inbox = self::API.'/conversations';
        $delivery = $inbox.'/delivery';

        $incoming = $this->actingAs($sender)->send($active, 'Incoming message');
        $unrelated = $this->send($private, 'Outside the recipient inbox');
        $outgoing = $this->actingAs($recipient)->send($active, 'Outgoing is the latest row');
        $newest = $this->actingAs($other)->send($second, 'Newest conversation');
        $this->actingAs($sender)->getJson("{$inbox}/{$active}/messages/{$incoming}")->assertOk()
            ->assertJsonPath('message.receipts.delivered', 0);

        $this->actingAs($recipient)->getJson($inbox.'?sync_delivery=1')->assertOk()
            ->assertJsonPath('conversations.0.id', $second)
            ->assertJsonPath('pending_delivery', [$newest, $incoming]);
        $this->actingAs($sender)->getJson("{$inbox}/{$active}/messages/{$incoming}")->assertOk()
            ->assertJsonPath('message.receipts.delivered', 0);
        $acknowledgement = ['message_ids' => [$newest, $incoming, $outgoing, $unrelated]];
        $this->actingAs($recipient)->putJson($delivery, $acknowledgement)->assertNoContent();
        $this->putJson($delivery, $acknowledgement)->assertNoContent();
        $this->assertDatabaseCount('tkit_receipt_events', 2);
        $this->getJson($inbox.'?sync_delivery=1')->assertOk()
            ->assertJsonPath('pending_delivery', [])
            ->assertJsonPath('unread_total', 2);
        $this->getJson("{$inbox}/{$active}")->assertOk()
            ->assertJsonPath('conversation.delivered_through', $incoming)
            ->assertJsonPath('conversation.read_through', 0);
        $this->actingAs($sender)->getJson("{$inbox}/{$active}/messages/{$incoming}")->assertOk()
            ->assertJsonPath('message.receipts.delivered', 1)
            ->assertJsonPath('message.receipts.read', 0);

        $this->actingAs($recipient)->putJson("{$inbox}/{$active}/receipt", ['read_through' => $incoming])
            ->assertOk()->assertJsonPath('unread_count', 0);
        $this->actingAs($sender)->getJson("{$inbox}/{$active}/messages/{$incoming}")->assertOk()
            ->assertJsonPath('message.receipts.delivered', 1)
            ->assertJsonPath('message.receipts.read', 1);
    }

    public function test_archive_and_disabled_receipts_keep_their_inbox_scope(): void
    {
        $recipient = $this->user('Recipient');
        $sender = $this->user('Sender');
        $chat = $this->direct($recipient, $sender);
        $inbox = self::API.'/conversations';
        $this->putJson("{$inbox}/{$chat}/archive", ['archived' => true])->assertNoContent();
        $incoming = $this->actingAs($sender)->send($chat, 'Archived delivery');

        $this->actingAs($recipient)->getJson($inbox.'?sync_delivery=1&notifications=1&notifications_after=0')
            ->assertOk()->assertJsonPath('pending_delivery', [])->assertJsonPath('notifications', []);
        $this->getJson($inbox.'?archived=1&sync_delivery=1')->assertOk()
            ->assertJsonPath('pending_delivery', [$incoming])->assertJsonPath('conversations.0.unread_count', 1);

        config(['inner-threads.features.receipts' => false]);
        $this->getJson($inbox.'?archived=1&sync_delivery=1')->assertOk()->assertJsonMissingPath('pending_delivery');
        $this->putJson($inbox.'/delivery', ['message_ids' => [$incoming]])->assertNotFound();
        $this->putJson("{$inbox}/{$chat}/receipt", ['read_through' => $incoming])->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertDatabaseCount('tkit_receipt_events', 0);
    }
}
