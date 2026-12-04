<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use TeamKrope\InnerThreads\Http\AssetController;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Support\BodyCipher;
use TeamKrope\InnerThreads\Tests\TestCase;

final class DirectMessagingTest extends TestCase
{
    public function test_package_widget_and_endpoints_require_a_signed_in_user(): void
    {
        $this->getJson(self::API.'/bootstrap')->assertUnauthorized();
        $this->assertStringNotContainsString('data-inner-threads', Blade::render('<x-inner-threads::widget />'));
        $this->actingAs($this->user('Hana'));
        $this->getJson(self::API.'/bootstrap')->assertOk()
            ->assertJsonPath('user.name', 'Hana')
            ->assertHeader('Cache-Control', 'no-store, private');
        $html = Blade::render('<x-inner-threads::widget mode="inline" side="left" accent="#1a2b3c" />');
        $this->assertStringContainsString('data-mode="inline"', $html);
        $this->assertStringContainsString('data-side="left"', $html);
        $this->assertStringContainsString('data-accent="#1a2b3c"', $html);
        $this->assertStringContainsString('data-api="/inner-threads/api/v1"', $html);
        $this->assertStringContainsString('data-label="Inner Threads"', $html);
        $assets = AssetController::baseUrl();
        $this->assertStringContainsString($assets.'/inner-threads.css', $html);
        $this->assertStringContainsString($assets.'/auto.js', $html);
    }

    public function test_encrypted_messages_are_idempotent_scoped_searchable_and_paginated(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $other = $this->user('Other');
        $chat = $this->direct($amina, $bilal);
        $this->assertSame($chat, $this->direct($bilal, $amina));
        $this->actingAs($amina);
        $key = (string) Str::uuid();
        $first = $this->send($chat, 'Confidential alpha', ['client_id' => $key]);
        $second = $this->send($chat, 'Second note', ['reply_to_id' => $first]);
        $stored = Message::query()->findOrFail($first);
        $this->assertTrue($stored->encrypted);
        $this->assertStringNotContainsString('Confidential alpha', $stored->body);

        $this->postJson(self::API."/conversations/{$chat}/messages", ['text' => 'Retry with the same key', 'client_id' => $key])
            ->assertOk()->assertJsonPath('message.id', $first)->assertJsonPath('message.text', 'Confidential alpha');
        $this->assertDatabaseCount('tkit_messages', 2);

        $this->actingAs($bilal)->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('unread_total', 2)->assertJsonPath('conversations.0.latest.text', 'Second note');
        $this->getJson(self::API."/conversations/{$chat}/messages?limit=1")->assertOk()
            ->assertJsonPath('messages.0.id', $second)
            ->assertJsonPath('messages.0.reply_to.text', 'Confidential alpha')
            ->assertJsonPath('next_before', $second);
        $this->getJson(self::API."/conversations/{$chat}/messages?before={$second}")->assertOk()
            ->assertJsonPath('messages.0.id', $first)->assertJsonPath('next_before', null);
        $this->getJson(self::API."/conversations/{$chat}/messages?after={$first}")->assertOk()
            ->assertJsonPath('messages.0.id', $second);
        $this->getJson(self::API.'/bootstrap')->assertOk()->assertJsonPath('features.message_search', false);
        $this->getJson(self::API.'/search?q=amina')->assertOk()->assertJsonPath('people.0.name', 'Amina')
            ->assertJsonCount(0, 'groups')->assertJsonCount(0, 'messages');
        $this->getJson(self::API.'/search?q=confidential')->assertOk()->assertJsonCount(0, 'messages');
        config(['inner-threads.features.message_search' => true]);
        $this->getJson(self::API.'/search?q=confidential')->assertOk()->assertJsonPath('messages.0.id', $first);
        $this->putJson(self::API."/conversations/{$chat}/receipt", ['read_through' => $second])->assertOk()
            ->assertJsonPath('read_through', $second)->assertJsonPath('delivered_through', $second);
        $this->getJson(self::API.'/conversations')->assertOk()->assertJsonPath('unread_total', 0);
        $this->actingAs($amina)->getJson(self::API."/conversations/{$chat}/messages/{$first}")->assertOk()
            ->assertJsonPath('message.receipts.read', 1);

        $this->actingAs($other)->getJson(self::API."/conversations/{$chat}/messages")->assertNotFound();
        $this->getJson(self::API.'/search?q=confidential')->assertOk()->assertJsonCount(0, 'messages');
    }

    public function test_inbox_pagination_and_validation(): void
    {
        config(['inner-threads.messages.inbox_page_size' => 1]);
        $amina = $this->user('Amina');
        $this->direct($amina, $this->user('Bilal'));
        $recent = $this->direct($amina, $this->user('Camelia'));
        $page = $this->getJson(self::API.'/conversations')->assertOk()->assertJsonPath('conversations.0.id', $recent);
        $cursor = $page->json('next_cursor');

        $this->assertIsString($cursor);
        $this->getJson(self::API.'/conversations?cursor='.rawurlencode($cursor))->assertOk()->assertJsonCount(1, 'conversations')
            ->assertJsonPath('next_cursor', null);
        $this->getJson(self::API.'/conversations?cursor=broken')->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }

    public function test_direct_lookup_is_read_only_and_respects_contact_access(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $camelia = $this->user('Camelia');
        $inactive = $this->user('Inactive', ['active' => false]);
        $lookup = self::API.'/conversations/direct?user_id=';

        $this->actingAs($amina)->getJson($lookup.$bilal->id)->assertOk()->assertJsonPath('conversation', null);
        $this->assertDatabaseCount('tkit_conversations', 0);
        $chat = $this->direct($bilal, $amina);
        $this->send($chat, 'Unread note');
        $this->actingAs($amina)->putJson(self::API."/conversations/{$chat}/archive", ['archived' => true])->assertNoContent();
        $this->getJson($lookup.$bilal->id)->assertOk()
            ->assertJsonPath('conversation.id', $chat)->assertJsonPath('conversation.archived', true)
            ->assertJsonPath('conversation.unread_count', 1)->assertJsonPath('conversation.read_through', 0);
        $this->getJson($lookup.$inactive->id)->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->getJson($lookup.$amina->id)->assertOk()->assertJsonPath('conversation', null);
        $this->actingAs($camelia)->getJson($lookup.$bilal->id)->assertOk()->assertJsonPath('conversation', null);
        $this->assertDatabaseCount('tkit_conversations', 1);
    }

    public function test_self_chat_uses_one_private_membership_and_does_not_create_unread_messages(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $chat = $this->direct($amina, $amina);
        $this->assertSame($chat, $this->direct($amina, $amina));
        $this->assertDatabaseCount('tkit_memberships', 1);
        $id = $this->send($chat, 'Remember the spare key');

        $this->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('conversations.0.title', 'Amina (You)')
            ->assertJsonPath('conversations.0.is_self', true)->assertJsonPath('unread_total', 0);
        $this->getJson(self::API.'/conversations/direct?user_id='.$amina->id)->assertOk()
            ->assertJsonPath('conversation.id', $chat)->assertJsonPath('conversation.member_count', 1);
        $this->getJson(self::API."/conversations/{$chat}/messages/{$id}")->assertOk()
            ->assertJsonPath('message.text', 'Remember the spare key');
        $this->actingAs($bilal)->getJson(self::API."/conversations/{$chat}/messages")->assertNotFound();
    }

    public function test_reactions_edits_hides_tombstones_and_reply_visibility(): void
    {
        $amina = $this->user('Amina');
        $bilal = $this->user('Bilal');
        $chat = $this->direct($amina, $bilal);
        $first = $this->send($chat, 'Initial words');
        $second = $this->send($chat, 'Quoted message', ['reply_to_id' => $first]);
        $base = self::API."/conversations/{$chat}/messages";
        $this->patchJson("{$base}/{$first}", ['text' => 'Edited words'])->assertOk()->assertJsonPath('message.text', 'Edited words');
        $this->actingAs($bilal)->patchJson("{$base}/{$first}", ['text' => 'Unauthorized'])->assertForbidden();
        $this->putJson("{$base}/{$second}/reaction", ['emoji' => '👍'])->assertOk()->assertJsonPath('message.reactions.0.mine', true);
        $this->putJson("{$base}/{$second}/reaction", ['emoji' => '👍'])->assertOk()->assertJsonPath('message.reactions.0.count', 1);
        $this->getJson("{$base}/{$second}/reactions")->assertOk()->assertJsonCount(1, 'reactions')
            ->assertJsonPath('reactions.0.name', 'Bilal')->assertJsonPath('reactions.0.is_me', true);
        $this->actingAs($amina)->getJson("{$base}/{$second}/reactions")->assertOk()
            ->assertJsonPath('reactions.0.emoji', '👍')->assertJsonPath('reactions.0.is_me', false);
        $this->actingAs($this->user('Outsider'))->getJson("{$base}/{$second}/reactions")->assertNotFound();
        $this->actingAs($bilal);
        $this->putJson("{$base}/{$second}/reaction", ['emoji' => null])->assertOk()->assertJsonCount(0, 'message.reactions');
        $this->deleteJson("{$base}/{$first}", ['scope' => 'me'])->assertNoContent();
        $this->getJson("{$base}/{$first}")->assertNotFound();
        $this->getJson("{$base}/{$first}/reactions")->assertNotFound();
        $this->getJson("{$base}/{$second}")->assertOk()->assertJsonPath('message.reply_to', null);
        $this->actingAs($amina)->getJson("{$base}/{$first}")->assertOk()->assertJsonPath('message.text', 'Edited words');
        $this->deleteJson("{$base}/{$first}", ['scope' => 'everyone'])->assertNoContent();
        $this->getJson("{$base}/{$first}")->assertOk()->assertJsonPath('message.text', null);
        $this->getJson("{$base}/{$first}/reactions")->assertNotFound();
        $this->assertDatabaseHas('tkit_messages', ['id' => $first, 'body' => null, 'encrypted' => false]);
        config(['inner-threads.features.message_search' => true]);
        $this->getJson(self::API.'/search?q=Edited')->assertOk()->assertJsonCount(0, 'messages');
    }

    public function test_plaintext_mode_mixed_rows_and_key_rotation(): void
    {
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $old = $this->send($chat, 'Old key');
        config(['inner-threads.encryption.enabled' => false]);
        $plain = $this->send($chat, 'Plaintext mode');
        $this->assertDatabaseHas('tkit_messages', ['id' => $plain, 'body' => 'Plaintext mode', 'encrypted' => false]);
        $this->getJson(self::API."/conversations/{$chat}/messages")->assertOk()->assertJsonPath('messages.0.text', 'Old key');

        config([
            'inner-threads.encryption.enabled' => true,
            'inner-threads.encryption.key' => 'base64:'.base64_encode(str_repeat('R', 32)),
            'inner-threads.encryption.previous_keys' => [config('app.key')],
        ]);
        $this->app->forgetInstance(BodyCipher::class);
        $this->artisan('inner-threads:reencrypt', ['--dry-run' => true])->assertExitCode(0);
        $this->assertDatabaseHas('tkit_messages', ['id' => $plain, 'encrypted' => false]);
        $this->artisan('inner-threads:reencrypt', ['--force' => true])->assertExitCode(0);
        config(['inner-threads.encryption.previous_keys' => []]);
        $this->app->forgetInstance(BodyCipher::class);
        $this->getJson(self::API."/conversations/{$chat}/messages")->assertOk()
            ->assertJsonPath('messages.0.id', $old)
            ->assertJsonPath('messages.0.text', 'Old key')
            ->assertJsonPath('messages.1.text', 'Plaintext mode');
        $this->assertDatabaseHas('tkit_messages', ['id' => $plain, 'encrypted' => true]);
    }

    public function test_feature_flags_and_edit_windows_are_enforced_on_the_server(): void
    {
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $message = $this->send($chat, 'Original');
        config([
            'inner-threads.features.reactions' => false,
            'inner-threads.features.search' => false,
            'inner-threads.messages.delete_window_minutes' => 30,
        ]);
        $this->getJson(self::API.'/search?q=original')->assertNotFound();
        $this->putJson(self::API."/conversations/{$chat}/messages/{$message}/reaction", ['emoji' => '👍'])->assertNotFound();
        $this->travel(31)->minutes();
        $this->patchJson(self::API."/conversations/{$chat}/messages/{$message}", ['text' => 'Late edit'])->assertForbidden();
        $this->deleteJson(self::API."/conversations/{$chat}/messages/{$message}", ['scope' => 'everyone'])->assertForbidden();
    }
}
