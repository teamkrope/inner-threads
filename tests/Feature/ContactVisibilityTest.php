<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Contracts\ContactRoleResolver;
use TeamKrope\InnerThreads\Contracts\PagedUserDirectory;
use TeamKrope\InnerThreads\Contracts\UserDirectory;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\EloquentDirectory;
use TeamKrope\InnerThreads\Tests\TestCase;

final class ContactVisibilityTest extends TestCase
{
    public function test_roles_are_opt_in_and_missing_rules_fail_closed(): void
    {
        $viewer = $this->user('Viewer');
        $contact = $this->user('Contact');
        config([
            'inner-threads.visibility.role_resolver' => 'UnusedResolver',
            'inner-threads.visibility.rules' => ['reader' => ['*']],
        ]);
        $this->actingAs($viewer)->getJson(self::API.'/people')->assertOk()
            ->assertJsonPath('people.0.id', (string) $contact->id);
        $this->direct($viewer, $contact);

        $this->enableRoles([$contact->id => ['reader']]);
        $this->getJson(self::API.'/people?inbox_page=1')->assertExactJson(['people' => [], 'next_inbox_page' => null]);
        $this->getJson(self::API.'/search?q=Contact')->assertOk()->assertJsonPath('people', []);
        $this->postJson(self::API.'/conversations/direct', ['user_id' => (string) $contact->id])->assertUnprocessable();
        $this->direct($viewer, $viewer);

        config(['inner-threads.visibility.role_resolver' => 'UnusedResolver']);
        $this->getJson(self::API.'/people')->assertStatus(500);
    }

    public function test_discovery_and_id_based_commands_apply_directional_rules(): void
    {
        $staff = $this->user('Alex Staff', ['active' => false]);
        $admin = $this->user('Alex Admin');
        $solicitor = $this->user('Alex Solicitor');
        $trainee = $this->user('Alex Trainee');
        $allowed = $this->user('Alex Support');
        $this->enableRoles([
            $admin->id => ['admin'],
            $solicitor->id => ['solicitor', 'helper'],
            $trainee->id => ['trainee'],
            $staff->id => ['solicitor'],
            $allowed->id => ['support'],
        ]);
        config(['inner-threads.visibility.rules' => [
            'admin' => ['*'], 'solicitor' => ['trainee'], 'helper' => ['support'], 'trainee' => [],
        ]]);
        $this->actingAs($solicitor);
        foreach (['people?include_groups=1', 'search?q=Alex', 'people?inbox_page=1'] as $endpoint) {
            $this->getJson(self::API.'/'.$endpoint)->assertOk()->assertJsonCount(2, 'people')
                ->assertJsonPath('people.0.id', (string) $allowed->id)
                ->assertJsonPath('people.1.id', (string) $trainee->id);
        }

        $this->getJson(self::API.'/conversations/direct?user_id='.$admin->id)->assertUnprocessable();
        $this->postJson(self::API.'/conversations/direct', ['user_id' => (string) $admin->id])->assertUnprocessable();
        $this->postJson(self::API.'/conversations/group', ['title' => 'Intake', 'user_ids' => [(string) $admin->id]])
            ->assertUnprocessable();
        $group = $this->postJson(self::API.'/conversations/group', ['title' => 'Intake', 'user_ids' => [(string) $trainee->id]])
            ->assertCreated()->json('conversation.id');
        $this->postJson(self::API."/conversations/{$group}/members", [
            'user_ids' => [(string) $allowed->id, (string) $admin->id],
        ])->assertUnprocessable();
        $this->getJson(self::API."/conversations/{$group}")->assertOk()->assertJsonCount(2, 'conversation.members');
        $this->postJson(self::API."/conversations/{$group}/members", ['user_ids' => [(string) $allowed->id]])->assertOk();

        $chat = $this->direct($solicitor, $trainee);
        $this->send($chat, 'Intake confirmed');
        $this->actingAs($trainee)->getJson(self::API."/conversations/{$chat}/messages")->assertOk()
            ->assertJsonPath('messages.0.text', 'Intake confirmed');
        $this->getJson(self::API."/conversations/{$group}")->assertOk()
            ->assertJsonFragment(['id' => (string) $solicitor->id, 'name' => 'Alex Solicitor', 'can_contact' => false]);
        $this->postJson(self::API."/conversations/{$group}/members", ['user_ids' => [(string) $admin->id]])->assertForbidden();
        $this->actingAs($admin)->getJson(self::API."/conversations/{$group}")->assertNotFound();
        $adminChat = $this->direct($admin, $solicitor);
        $this->actingAs($solicitor)->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonMissingPath('conversations.2')
            ->assertJsonMissing(['title' => 'Alex Admin']);
        $this->actingAs($admin)->send($adminChat, 'Privileged user started a conversation');
        $this->actingAs($solicitor)->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonFragment(['id' => $adminChat, 'title' => 'Alex Admin']);
    }

    public function test_roles_and_shared_accounts_cannot_expand_the_host_workspace_scope(): void
    {
        config(['inner-threads.directory' => TeamContactDirectory::class]);
        $alpha = $this->user('Alpha viewer');
        $beta = $this->user('Beta viewer', ['team' => 'beta']);
        $support = $this->user('Shared helpdesk', ['team' => 'platform']);
        $outside = $this->user('Beta staff', ['team' => 'beta']);
        $this->enableRoles([$alpha->id => ['viewer'], $beta->id => ['viewer'], $outside->id => ['staff']]);
        config([
            'inner-threads.visibility.rules' => ['viewer' => ['staff']],
            'inner-threads.visibility.shared_contacts' => ['alpha' => [(string) $support->id, (string) $outside->id]],
        ]);
        $this->actingAs($alpha)->getJson(self::API.'/people?inbox_page=1')->assertOk()
            ->assertJsonCount(1, 'people')->assertJsonPath('people.0.id', (string) $support->id);
        $this->postJson(self::API.'/conversations/direct', ['user_id' => (string) $outside->id])->assertUnprocessable();
        $chat = $this->direct($alpha, $support);
        $this->actingAs($beta)->getJson(self::API.'/people')->assertOk()
            ->assertJsonCount(1, 'people')->assertJsonPath('people.0.id', (string) $outside->id);
        $this->postJson(self::API.'/conversations/direct', ['user_id' => (string) $support->id])->assertUnprocessable();
        $this->getJson(self::API."/conversations/{$chat}")->assertNotFound();
    }

    public function test_search_and_sidebar_can_reach_contacts_after_filtered_candidates(): void
    {
        $viewer = $this->user('Viewer');
        $contact = $this->user('Contact Z');
        DB::table('users')->insert(array_map(static fn (int $index): array => [
            'name' => sprintf('Contact %03d', $index),
        ], range(1, 100)));
        $this->enableRoles([$viewer->id => ['viewer'], $contact->id => ['contact']]);
        config(['inner-threads.visibility.rules' => ['viewer' => ['contact']]]);
        $this->actingAs($viewer)->getJson(self::API.'/people?q=Contact')->assertOk()
            ->assertJsonCount(1, 'people')->assertJsonPath('people.0.id', (string) $contact->id);
        $this->getJson(self::API.'/people?inbox_page=1')->assertOk()
            ->assertExactJson(['people' => [], 'next_inbox_page' => 2]);
        $this->getJson(self::API.'/people?inbox_page=6')->assertOk()
            ->assertJsonCount(1, 'people')->assertJsonPath('people.0.id', (string) $contact->id)
            ->assertJsonPath('next_inbox_page', null);
    }

    public function test_role_search_never_bypasses_a_custom_directory_search(): void
    {
        $viewer = $this->user('Viewer');
        $this->user('Contact');
        $this->enableRoles([$viewer->id => ['viewer']]);
        config(['inner-threads.visibility.rules' => ['viewer' => ['*']]]);
        app()->instance(UserDirectory::class, new class extends EloquentDirectory
        {
            public function search(Context $context, string $query, int $limit): array
            {
                return [];
            }
        });
        $this->actingAs($viewer)->getJson(self::API.'/people?q=Contact')->assertExactJson(['people' => []]);
        $this->getJson(self::API.'/people?inbox_page=1')->assertExactJson(['people' => [], 'next_inbox_page' => null]);
    }

    public function test_profile_photos_follow_visibility_and_existing_membership(): void
    {
        $owner = $this->user('Photo owner');
        $contact = $this->user('Existing member');
        $outsider = $this->user('Outsider');
        $chat = $this->direct($owner, $contact);
        $this->send($chat, 'Saved conversation');
        $this->direct($owner, $outsider);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII=');
        $photo = $this->post(self::API.'/profile/photo', ['photo' => UploadedFile::fake()->createWithContent('avatar.png', $png)],
            ['Accept' => 'application/json'])->assertOk()->json('user.avatar_url');
        $this->enableRoles([$owner->id => ['admin'], $contact->id => ['viewer'], $outsider->id => ['viewer']]);
        config(['inner-threads.visibility.rules' => ['viewer' => []]]);
        $this->actingAs($outsider)->get($photo)->assertNotFound();
        $this->actingAs($contact)->get($photo)->assertOk()->assertContent($png);
        $this->getJson(self::API."/conversations/{$chat}")->assertOk()
            ->assertJsonPath('conversation.title', 'Photo owner')->assertJsonPath('conversation.avatar_url', $photo);
        $this->send($chat, 'Still a member');
    }

    private function enableRoles(array $roles): void
    {
        app()->instance(FixtureContactRoles::class, new FixtureContactRoles($roles));
        config([
            'inner-threads.visibility.enabled' => true,
            'inner-threads.visibility.role_resolver' => FixtureContactRoles::class,
        ]);
    }
}

final class FixtureContactRoles implements ContactRoleResolver
{
    public function __construct(private readonly array $roles) {}

    public function roles(Context $context, array $userIds): array
    {
        return array_intersect_key($this->roles, array_fill_keys($userIds, true));
    }
}

final class TeamContactDirectory extends EloquentDirectory implements PagedUserDirectory
{
    public function workspace(Request $request, Authenticatable $viewer): string
    {
        return $viewer->team;
    }

    protected function visibleUsers(Context $context): Builder
    {
        return parent::visibleUsers($context)->whereIn('team', [$context->workspaceKey, 'platform']);
    }
}
