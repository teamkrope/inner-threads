<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\EloquentDirectory;
use TeamKrope\InnerThreads\Support\Realtime;
use TeamKrope\InnerThreads\Tests\TestCase;

final class GroupMessagingTest extends TestCase
{
    public function test_group_title_limit_applies_to_creation_and_rename(): void
    {
        $owner = $this->user('Owner');
        $member = $this->user('Member');
        $this->actingAs($owner)->getJson(self::API.'/bootstrap')->assertOk()->assertJsonPath('limits.group_name', 70);
        $path = self::API.'/conversations/group';
        $members = ['user_ids' => [(string) $member->id]];
        $title = str_repeat('é', 70);
        $this->postJson($path, [...$members, 'title' => $title.'é'])->assertUnprocessable()->assertJsonValidationErrors('title');
        $chat = $this->postJson($path, [...$members, 'title' => $title])->assertCreated()
            ->assertJsonPath('conversation.title', $title)->json('conversation.id');

        $path = self::API.'/conversations/'.$chat;
        $this->patchJson($path, ['title' => str_repeat('x', 71)])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->getJson($path)->assertOk()->assertJsonPath('conversation.title', $title);
        $this->patchJson($path, ['title' => str_repeat('🌙', 70)])->assertOk()->assertJsonPath('conversation.title', str_repeat('🌙', 70));
    }

    public function test_roles_member_visibility_mentions_receipts_and_archive(): void
    {
        $owner = $this->user('Owner');
        $member = $this->user('Member');
        $later = $this->user('Later');
        $outsider = $this->user('Outsider');
        $chat = $this->actingAs($owner)->postJson(self::API.'/conversations/group', [
            'title' => 'Design crew', 'user_ids' => [(string) $member->id],
        ])->assertCreated()->assertJsonPath('conversation.role', 'owner')->json('conversation.id');
        $path = self::API."/conversations/{$chat}";
        $early = $this->send($chat, 'Prior work');
        $this->postJson("{$path}/members", ['user_ids' => [(string) $later->id]])->assertOk();
        $this->postJson("{$path}/messages", ['text' => 'outsider mention', 'mentions' => [(string) $outsider->id]])->assertUnprocessable();
        $new = $this->send($chat, 'Welcome @Later', ['mentions' => [(string) $later->id], 'reply_to_id' => $early]);

        $this->actingAs($later)->getJson("{$path}/messages")->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $new)
            ->assertJsonPath('messages.0.reply_to', null)
            ->assertJsonPath('messages.0.mentions.0', (string) $later->id);
        $this->putJson("{$path}/receipt", ['read_through' => $early])->assertNotFound();
        $this->putJson("{$path}/receipt", ['delivered_through' => $new])->assertOk();
        $this->patchJson($path, ['title' => 'Unauthorized'])->assertForbidden();
        $this->actingAs($outsider)->getJson($path)->assertNotFound();

        $this->actingAs($owner)->getJson("{$path}/messages/{$early}")->assertOk()->assertJsonPath('message.receipts.recipients', 1);
        $this->getJson("{$path}/messages/{$new}")->assertOk()->assertJsonPath('message.receipts.delivered', 1);
        $this->deleteJson("{$path}/members")->assertUnprocessable();
        $this->patchJson("{$path}/members", ['user_id' => (string) $member->id, 'role' => 'owner'])->assertOk()
            ->assertJsonPath('conversation.role', 'admin');
        $this->actingAs($member)->deleteJson("{$path}/members", ['user_id' => (string) $later->id])->assertNoContent();
        $this->actingAs($later)->getJson("{$path}/messages/{$new}")->assertNotFound();
        $this->actingAs($member)->deleteJson($path)->assertNoContent();
        $this->getJson($path)->assertNotFound();
        $this->assertDatabaseCount('tkit_messages', 2);
    }

    public function test_conversation_picker_finds_only_groups_the_viewer_can_open(): void
    {
        $owner = $this->user('Owner');
        $member = $this->user('Member');
        $outsider = $this->user('Outsider');
        $path = self::API.'/conversations/group';
        $group = $this->actingAs($owner)->postJson($path, [
            'title' => 'Shop floor', 'user_ids' => [(string) $member->id],
        ])->assertCreated()->json('conversation.id');
        $this->postJson($path, [
            'title' => 'Shop office', 'user_ids' => [(string) $outsider->id],
        ])->assertCreated();

        $people = self::API.'/people';
        $picker = $people.'?include_groups=1';
        $this->actingAs($member)->getJson($people)->assertOk()->assertJsonMissingPath('groups');
        $this->getJson($picker)->assertOk()->assertJsonPath('groups', [
            ['id' => $group, 'title' => 'Shop floor'],
        ]);
        $this->getJson($picker.'&q=FLO')->assertOk()->assertJsonPath('groups.0.id', $group);
        $this->getJson($picker.'&q=office')->assertOk()->assertJsonCount(0, 'groups');
        $this->putJson(self::API."/conversations/{$group}/archive", ['archived' => true])->assertNoContent();
        $this->getJson($picker)->assertOk()->assertJsonCount(0, 'groups');
        $this->getJson($picker.'&q=floor')->assertOk()->assertJsonPath('groups.0.id', $group);
        config(['inner-threads.features.groups' => false]);
        $this->getJson($picker.'&q=floor')->assertOk()->assertJsonCount(0, 'groups');
    }

    public function test_workspace_and_directory_rules_apply_to_discovery_and_existing_records(): void
    {
        config(['inner-threads.directory' => TeamDirectory::class]);
        $a = $this->user('Alpha user');
        $b = $this->user('Alpha peer');
        $remote = $this->user('Beta user', ['team' => 'beta']);
        $inactive = $this->user('Inactive user', ['active' => false]);
        $chat = $this->direct($a, $b);
        $this->send($chat, 'Workspace-only words');
        $path = self::API."/conversations/{$chat}";
        $this->getJson(self::API.'/people')->assertOk()->assertJsonCount(1, 'people')->assertJsonPath('people.0.name', 'Alpha peer');
        foreach ([$remote, $inactive] as $candidate) {
            $this->postJson(self::API.'/conversations/direct', ['user_id' => (string) $candidate->id])
                ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        }

        $b->update(['team' => 'beta']);
        $this->actingAs($b)->getJson($path)->assertNotFound();
        $this->getJson(self::API.'/search?q=Workspace')->assertOk()->assertJsonCount(0, 'messages');
        config(['inner-threads.realtime.enabled' => true]);
        $channel = $this->getJson(self::API.'/bootstrap')->assertOk()->json('realtime.channel');
        $this->assertSame(Realtime::channel(hash('sha256', 'beta'), Context::encode((string) $b->id)), $channel);
        $this->assertNotSame(Realtime::channel(hash('sha256', 'alpha'), Context::encode((string) $b->id)), $channel);
        $this->assertLessThan(164, strlen('private-'.$channel));
    }
}

final class TeamDirectory extends EloquentDirectory
{
    public function workspace(Request $request, Authenticatable $viewer): string
    {
        return $viewer->team;
    }

    protected function visibleUsers(Context $context): Builder
    {
        return parent::visibleUsers($context)->where('team', $context->viewer->team);
    }
}
