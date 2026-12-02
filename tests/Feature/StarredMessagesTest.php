<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Tests\TestCase;

final class StarredMessagesTest extends TestCase
{
    public function test_stars_are_private_idempotent_and_removed_with_visibility(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $other = $this->user('Other');
        $chat = $this->direct($amina, $bilal);
        $first = $this->send($chat, 'A shared message');
        $second = $this->send($chat, 'Another message');
        $firstPath = self::API."/conversations/{$chat}/messages/{$first}";
        $secondPath = self::API."/conversations/{$chat}/messages/{$second}";
        $stars = self::API.'/starred-messages';

        $this->putJson($firstPath.'/star', ['starred' => true])->assertOk()->assertJsonPath('starred', true);
        $this->putJson($firstPath.'/star', ['starred' => true])->assertOk();
        $this->assertDatabaseCount('tkit_starred_messages', 1);
        $this->getJson($firstPath)->assertOk()->assertJsonPath('message.starred', true);
        $this->getJson($stars)->assertOk()->assertJsonPath('messages.0.text', 'A shared message')
            ->assertJsonPath('messages.0.conversation_title', 'Bilal');

        $this->actingAs($other)->putJson($firstPath.'/star', ['starred' => true])->assertNotFound();
        $this->actingAs($bilal)->getJson($stars)->assertOk()->assertJsonCount(0, 'messages');
        $this->getJson($firstPath)->assertOk()->assertJsonPath('message.starred', false);
        $this->putJson($firstPath.'/star', ['starred' => true])->assertOk();
        $this->putJson($secondPath.'/star', ['starred' => true])->assertOk();
        $this->deleteJson($firstPath, ['scope' => 'me'])->assertNoContent();
        $this->putJson($firstPath.'/star', ['starred' => true])->assertNotFound();
        $this->getJson($stars)->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $second);
        $this->actingAs($amina)->getJson($stars)->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $first);
        $this->putJson($firstPath.'/star', ['starred' => false])->assertOk()->assertJsonPath('starred', false);
        $this->getJson($stars)->assertOk()->assertJsonCount(0, 'messages');
        $this->deleteJson($secondPath, ['scope' => 'everyone'])->assertNoContent();
        $this->actingAs($bilal)->getJson($stars)->assertOk()->assertJsonCount(0, 'messages');
        $this->putJson($secondPath.'/star', ['starred' => true])->assertNotFound();
        $this->assertDatabaseCount('tkit_starred_messages', 0);
    }

    public function test_saved_history_uses_an_exclusive_cursor(): void
    {
        $amina = $this->user('Amina');
        $chat = $this->direct($amina, $this->user('Bilal'));
        $membershipId = DB::table('tkit_memberships')->where('conversation_id', $chat)->orderBy('id')->value('id');
        $ids = [];
        for ($index = 1; $index <= 31; $index++) {
            $ids[] = $this->send($chat, "Message {$index}");
        }
        DB::table('tkit_starred_messages')->insert(array_map(fn (int $id): array => [
            'membership_id' => $membershipId, 'message_id' => $id,
        ], $ids));

        $stars = self::API.'/starred-messages';
        $page = $this->getJson($stars)->assertOk()->assertJsonCount(30, 'messages')
            ->assertJsonPath('messages.0.id', $ids[30])->assertJsonPath('next_before', $ids[1]);
        $this->getJson($stars.'?before='.$page->json('next_before'))->assertOk()->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $ids[0])->assertJsonPath('next_before', null);
    }
}
