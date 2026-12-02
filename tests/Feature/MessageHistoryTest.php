<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Tests\TestCase;

final class MessageHistoryTest extends TestCase
{
    public function test_latest_history_and_cursors_stay_bounded_for_long_conversations(): void
    {
        $sender = $this->user('Sender');
        $reader = $this->user('Reader');
        $chat = $this->direct($sender, $reader);
        $path = self::API."/conversations/{$chat}/messages";
        $data = [];
        for ($i = 1; $i <= 320; $i++) {
            $data[] = [
                'conversation_id' => $chat,
                'sender' => Context::encode((string) $sender->id),
                'body' => 'History note '.$i,
                'created_at' => now()->subDays(320 - $i),
            ];
        }
        foreach (array_chunk($data, 80) as $batch) {
            Message::query()->insert($batch);
        }

        $this->actingAs($reader);
        $latest = $this->getJson($path.'?snapshot=')->assertOk()
            ->assertJsonCount(40, 'messages')->assertJsonPath('messages.0.text', 'History note 281')
            ->assertJsonPath('messages.39.text', 'History note 320')->json();
        $this->getJson($path.'?snapshot='.$latest['snapshot'])
            ->assertOk()->assertExactJson(['unchanged' => true, 'snapshot' => $latest['snapshot']]);

        $older = $this->getJson($path.'?before='.$latest['next_before'])->assertOk()
            ->assertJsonCount(40, 'messages')->assertJsonPath('messages.0.text', 'History note 241')
            ->assertJsonPath('messages.39.text', 'History note 280')->json();
        $this->getJson($path.'?after='.$older['messages'][39]['id'].'&limit=10')->assertOk()
            ->assertJsonCount(10, 'messages')->assertJsonPath('messages.0.text', 'History note 281')
            ->assertJsonPath('messages.9.text', 'History note 290');
        $this->getJson($path.'?limit=101')->assertUnprocessable();

        $this->deleteJson($path.'/'.$latest['messages'][39]['id'], ['scope' => 'me'])->assertNoContent();
        $this->getJson($path.'?snapshot='.$latest['snapshot'])->assertOk()
            ->assertJsonCount(40, 'messages')->assertJsonPath('messages.39.text', 'History note 319');
        $this->getJson(self::API.'/conversations/'.$chat)->assertOk()
            ->assertJsonPath('conversation.latest.text', 'History note 319');
    }
}
