<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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
            ->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.group_event', 'members_added')
            ->assertJsonPath('messages.0.text', 'Owner added you.')
            ->assertJsonPath('messages.1.id', $new)
            ->assertJsonPath('messages.1.reply_to', null)
            ->assertJsonPath('messages.1.mentions.0', (string) $later->id);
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
        $this->assertDatabaseCount('tkit_messages', 6);
    }

    public function test_activity_and_private_group_photos_follow_group_permissions(): void
    {
        $owner = $this->user('Owner');
        $member = $this->user('Member');
        $added = $this->user('New Member');
        $outsider = $this->user('Outsider');
        $inbox = self::API.'/conversations';
        $group = $this->actingAs($owner)->postJson($inbox.'/group', [
            'title' => 'Workshop', 'user_ids' => [(string) $member->id],
        ])->assertCreated()->json('conversation.id');
        $path = $inbox.'/'.$group;

        $created = $this->getJson($path.'/messages')->assertOk()
            ->assertJsonPath('messages.0.text', 'You created this group.')
            ->assertJsonPath('messages.0.receipts', null)->json('messages.0.id');
        $this->deleteJson($path.'/messages/'.$created, ['scope' => 'me'])->assertNotFound();
        $this->putJson($path.'/messages/'.$created.'/star', ['starred' => true])->assertNotFound();

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII=');
        $upload = fn () => ['photo' => UploadedFile::fake()->createWithContent('group.png', $png)];
        $headers = ['Accept' => 'application/json'];
        $this->actingAs($member)->post($path.'/photo', $upload(), $headers)->assertForbidden();
        $this->actingAs($owner)->patchJson($path, ['title' => 'Night shift'])->assertOk();
        $this->patchJson($path, ['title' => 'Night shift'])->assertOk();
        $photo = $this->post($path.'/photo', $upload(), $headers)->assertOk()->json('conversation.avatar_url');
        $this->post($path.'/photo', $upload(), $headers)->assertOk()->assertJsonPath('conversation.avatar_url', $photo);
        $picker = self::API.'/people?include_groups=1';
        $this->actingAs($outsider)->get($photo)->assertNotFound();
        $this->getJson($picker)->assertOk()->assertJsonCount(0, 'groups');
        $this->actingAs($member)->get($photo)->assertOk()->assertContent($png)->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($picker)->assertOk()->assertJsonPath('groups.0.avatar_url', $photo);
        $this->getJson($inbox.'?notifications=1&notifications_after=0&sync_delivery=1')->assertOk()
            ->assertJsonPath('unread_total', 0)->assertJsonPath('notifications', [])->assertJsonPath('pending_delivery', []);

        $this->actingAs($owner)->postJson($path.'/members', ['user_ids' => [(string) $added->id]])->assertOk();
        $this->actingAs($added)->getJson($path.'/messages')->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.text', 'Owner added you.');
        $this->actingAs($owner)->deleteJson($path.'/members', ['user_id' => (string) $member->id])->assertNoContent();
        $this->actingAs($member)->get($photo)->assertNotFound();
        $this->actingAs($added)->deleteJson($path.'/members')->assertNoContent();
        $this->actingAs($owner)->deleteJson($path.'/photo')->assertOk()->assertJsonPath('conversation.avatar_url', null);
        $this->get($photo)->assertNotFound();
        $history = $this->getJson($path.'/messages')->assertOk()->json('messages');
        $this->assertSame([
            'created', 'renamed', 'photo_changed', 'members_added', 'member_removed', 'member_left', 'photo_removed',
        ], array_column($history, 'group_event'));
        $this->assertSame('You removed Member.', $history[4]['text']);
        $this->assertSame('New Member left the group.', $history[5]['text']);
        $this->getJson($inbox)->assertOk()->assertJsonPath('conversations.0.latest.text', 'You removed the group photo.');
    }

    public function test_everyone_mention_keeps_its_identity_until_it_is_replaced(): void
    {
        $owner = $this->user('Owner');
        $member = $this->user('Member');
        $other = $this->user('Another');
        $path = self::API.'/conversations';
        $chat = $this->actingAs($owner)->postJson($path.'/group', [
            'title' => 'Workshop', 'user_ids' => [(string) $member->id, (string) $other->id],
        ])->assertCreated()->json('conversation.id');
        $message = $this->send($chat, 'hello @all', ['mention_all' => true]);
        $messagePath = $path.'/'.$chat.'/messages/'.$message;
        $this->actingAs($member)->getJson($messagePath)->assertOk()
            ->assertJsonPath('message.mention_all', true)->assertJsonCount(2, 'message.mentions');
        $this->actingAs($owner)->patchJson($messagePath, ['text' => 'hello @Member', 'mentions' => [(string) $member->id]])
            ->assertOk()->assertJsonPath('message.mention_all', false)->assertJsonPath('message.mentions', [(string) $member->id]);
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
