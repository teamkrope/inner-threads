<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use TeamKrope\InnerThreads\Tests\TestCase;

final class BrowserNotificationsTest extends TestCase
{
    public function test_notifications_include_incoming_unread_messages_beyond_the_first_inbox_page(): void
    {
        config(['inner-threads.messages.inbox_page_size' => 1]);
        $viewer = $this->user('Amina');
        $peer = $this->user('Bilal');
        $other = $this->user('Cami');
        $first = $this->direct($viewer, $peer);
        $second = $this->direct($viewer, $other);
        $inbox = self::API.'/conversations';

        $old = $this->actingAs($peer)->send($first, 'Existing unread history');
        $snapshot = $this->actingAs($viewer)->getJson($inbox.'?notifications=1')->assertOk()
            ->assertJsonPath('notification_cursor', $old)->assertJsonPath('notifications', []);
        $after = $snapshot->json('notification_cursor');
        $incoming = $this->actingAs($peer)->send($first, 'Incoming between polls');
        $this->actingAs($viewer)->send($first, 'An outgoing message before polling');
        $otherIncoming = $this->actingAs($other)->send($second, 'New first-page chat');
        $this->actingAs($viewer)->getJson($inbox.'?notifications=1&notifications_after='.$after)
            ->assertOk()
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.id', $second)
            ->assertJsonPath('unread_total', 3)
            ->assertJsonCount(2, 'notifications')
            ->assertJsonFragment(['conversation_id' => $first, 'message_id' => $incoming])
            ->assertJsonFragment(['conversation_id' => $second, 'message_id' => $otherIncoming]);
        $this->putJson("{$inbox}/{$first}/receipt", ['read_through' => $incoming])->assertOk()->assertJsonPath('unread_count', 0);
        $this->getJson($inbox.'?notifications=1&sync_unread=1&notifications_after='.$after)->assertOk()
            ->assertJsonPath('unread_total', 1)
            ->assertJsonMissingPath('unread_counts.'.$first)
            ->assertJsonPath('unread_counts.'.$second, 1)
            ->assertJsonPath('notifications', [['conversation_id' => $second, 'message_id' => $otherIncoming]]);
    }

    public function test_mute_and_archive_keep_unread_counts_and_do_not_replay_notifications(): void
    {
        $viewer = $this->user('Amina');
        $peer = $this->user('Bilal');
        $chat = $this->direct($viewer, $peer);
        $inbox = self::API.'/conversations';
        $thread = $inbox.'/'.$chat;
        $updates = $inbox.'?notifications=1&notifications_after=0';

        $this->putJson($thread.'/archive', ['archived' => true])->assertNoContent();
        $this->actingAs($peer)->send($chat, 'Received while archived');
        $this->actingAs($viewer)->getJson($updates)->assertOk()
            ->assertJsonPath('unread_total', 0)->assertJsonPath('notifications', []);
        $this->getJson($inbox.'?archived=1&sync_unread=1')->assertOk()
            ->assertJsonPath('conversations.0.unread_count', 1)
            ->assertJsonPath('unread_counts.'.$chat, 1);
        $this->getJson($inbox.'?unread=1')->assertOk()->assertJsonCount(0, 'conversations');
        $this->putJson($thread.'/archive', ['archived' => false])->assertNoContent();
        $this->getJson($updates)->assertOk()->assertJsonPath('unread_total', 1)->assertJsonPath('notifications', []);

        $this->putJson($thread.'/preferences', ['muted' => true])->assertNoContent();
        $this->actingAs($peer)->send($chat, 'Received while muted');
        $this->actingAs($viewer)->getJson($updates)->assertOk()
            ->assertJsonPath('unread_total', 2)->assertJsonPath('notifications', []);
        $this->putJson($thread.'/preferences', ['muted' => false])->assertNoContent();
        $this->getJson($updates)->assertOk()->assertJsonPath('unread_total', 2)->assertJsonPath('notifications', []);

        $new = $this->actingAs($peer)->send($chat, 'Received after restoring notifications');
        $this->actingAs($viewer)->getJson($updates)->assertOk()
            ->assertJsonPath('unread_total', 3)
            ->assertJsonPath('notifications', [['conversation_id' => $chat, 'message_id' => $new]]);
        $this->actingAs($peer)->deleteJson($thread.'/messages/'.$new, ['scope' => 'everyone'])->assertNoContent();
        $this->actingAs($viewer)->getJson($updates)->assertOk()
            ->assertJsonPath('unread_total', 2)->assertJsonPath('notifications', []);
    }
}
