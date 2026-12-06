<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use TeamKrope\InnerThreads\Tests\TestCase;

final class ConversationArchiveTest extends TestCase
{
    public function test_direct_archive_is_private_and_can_be_restored_without_losing_history(): void
    {
        $alice = $this->user('Alice');
        $bob = $this->user('Bob');
        $outsider = $this->user('Outsider');
        $id = $this->direct($alice, $bob);
        $inbox = self::API.'/conversations';
        $chat = $inbox.'/'.$id;

        $this->actingAs($bob);
        $first = $this->send($id, 'Before archiving');
        $this->actingAs($alice)->getJson($inbox)->assertOk()->assertJsonPath('unread_total', 1);
        $this->putJson($chat.'/archive', ['archived' => true])->assertNoContent();
        $this->putJson($chat.'/archive', ['archived' => true])->assertNoContent();
        $this->getJson($inbox)->assertOk()->assertJsonCount(0, 'conversations')->assertJsonPath('unread_total', 0);
        $this->getJson($inbox.'?archived=1')->assertOk()->assertJsonPath('conversations.0.id', $id)
            ->assertJsonPath('conversations.0.archived', true)->assertJsonPath('conversations.0.unread_count', 1)
            ->assertJsonPath('unread_total', 0);
        $this->getJson($inbox.'?unread=1&archived=1')->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson($chat.'/messages')->assertOk()->assertJsonPath('messages.0.id', $first);

        $this->actingAs($bob)->getJson($inbox)->assertOk()->assertJsonPath('conversations.0.archived', false);
        $this->getJson($inbox.'?archived=1')->assertOk()->assertJsonCount(0, 'conversations');
        $second = $this->send($id, 'While archived');
        $this->actingAs($outsider)->putJson($chat.'/archive', ['archived' => false])->assertNotFound();

        $this->actingAs($alice)->getJson($inbox)->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson($chat)->assertOk()->assertJsonPath('conversation.archived', true)
            ->assertJsonPath('conversation.latest.id', $second)->assertJsonPath('conversation.unread_count', 2);
        $this->putJson($chat.'/archive', [])->assertUnprocessable();
        $this->putJson($chat.'/archive', ['archived' => false])->assertNoContent();
        $this->getJson($inbox.'?archived=1')->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson($inbox)->assertOk()->assertJsonPath('conversations.0.id', $id)
            ->assertJsonPath('conversations.0.archived', false)->assertJsonPath('unread_total', 2);
    }

    public function test_group_members_can_archive_their_copy_and_paginate_archived_chats(): void
    {
        config(['inner-threads.messages.inbox_page_size' => 1]);
        $owner = $this->user('Owner');
        $member = $this->user('Member');
        $inbox = self::API.'/conversations';
        $group = $this->actingAs($owner)->postJson($inbox.'/group', [
            'title' => 'Operations', 'user_ids' => [(string) $member->id],
        ])->assertCreated()->json('conversation.id');
        $direct = $this->direct($member, $owner);
        $this->putJson($inbox.'/'.$group.'/archive', ['archived' => true])->assertNoContent();
        $this->putJson($inbox.'/'.$direct.'/archive', ['archived' => true])->assertNoContent();
        $this->getJson($inbox)->assertOk()->assertJsonCount(0, 'conversations');
        $cursor = $this->getJson($inbox.'?archived=1')->assertOk()
            ->assertJsonPath('conversations.0.id', $group)->json('next_cursor');
        $this->assertNotEmpty($cursor);
        $this->getJson($inbox.'?archived=1&cursor='.rawurlencode($cursor))->assertOk()
            ->assertJsonPath('conversations.0.id', $direct)->assertJsonPath('next_cursor', null);

        $this->actingAs($owner)->getJson($inbox.'/'.$group)->assertOk()->assertJsonPath('conversation.archived', false);
        $this->getJson($inbox.'?archived=1')->assertOk()->assertJsonCount(0, 'conversations');
    }

    public function test_unread_filter_paginates_active_threads_and_receipts_return_the_remaining_count(): void
    {
        config(['inner-threads.messages.inbox_page_size' => 1]);
        $viewer = $this->user('Viewer');
        $first = $this->user('First');
        $second = $this->user('Second');
        $archivedPeer = $this->user('Archived');
        $readPeer = $this->user('Read');
        $inbox = self::API.'/conversations';

        $older = $this->direct($first, $viewer);
        $firstMessage = $this->send($older, 'One');
        $lastMessage = $this->send($older, 'Two');
        $newer = $this->direct($second, $viewer);
        $this->send($newer, 'Unread from a different person');
        $archived = $this->direct($archivedPeer, $viewer);
        $this->send($archived, 'Unread in an archived thread');
        $this->actingAs($viewer)->putJson($inbox.'/'.$archived.'/archive', ['archived' => true])->assertNoContent();
        $read = $this->direct($viewer, $readPeer);
        $this->send($read, 'The most recent chat has no unread messages');

        $this->getJson($inbox)->assertOk()->assertJsonPath('conversations.0.id', $read)->assertJsonPath('unread_total', 3);
        $firstPage = $this->getJson($inbox.'?unread=1')->assertOk()
            ->assertJsonPath('conversations.0.id', $newer)->assertJsonPath('conversations.0.unread_count', 1);
        $cursor = $firstPage->json('next_cursor');
        $this->assertIsString($cursor);
        $this->getJson($inbox.'?unread=1&cursor='.rawurlencode($cursor))->assertOk()
            ->assertJsonPath('conversations.0.id', $older)->assertJsonPath('conversations.0.unread_count', 2);
        $this->getJson($inbox.'?archived=1')->assertOk()->assertJsonPath('conversations.0.id', $archived)
            ->assertJsonPath('conversations.0.unread_count', 1);

        $receipt = $inbox.'/'.$older.'/receipt';
        $this->putJson($receipt, ['read_through' => $firstMessage])->assertOk()->assertJsonPath('unread_count', 1);
        $this->putJson($receipt, ['read_through' => $lastMessage])->assertOk()->assertJsonPath('unread_count', 0);
        $this->getJson($inbox.'?unread=1')->assertOk()->assertJsonPath('conversations.0.id', $newer)
            ->assertJsonPath('next_cursor', null);
    }
}
