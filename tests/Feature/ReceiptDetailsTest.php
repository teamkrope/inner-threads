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
}
