<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Membership;

final class ConversationCommands
{
    public const MAX_GROUP_TITLE_LENGTH = 70;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly ContactVisibility $contacts,
        private readonly Realtime $realtime,
    ) {}

    public function direct(Context $context, string $person): Conversation
    {
        [$participants, $pair] = $this->directPair($context, $person);

        return DB::transaction(function () use ($context, $participants, $pair): Conversation {
            $scope = ['workspace' => $context->workspace, 'direct_key' => $pair];

            DB::table('tkit_conversations')->insertOrIgnore([
                ...$scope,
                'type' => 'direct',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $conversation = Conversation::query()->where($scope)->lockForUpdate()->firstOrFail();
            foreach ($participants as $participant) {
                $conversation->members()->firstOrCreate(['actor' => $participant]);
            }

            return $conversation;
        }, 3);
    }

    public function existingDirect(Context $context, string $person): ?Conversation
    {
        [, $pair] = $this->directPair($context, $person);

        return $this->access->inbox($context, null)->where('type', 'direct')->where('direct_key', $pair)->first();
    }

    public function group(Context $context, string $title, array $people): Conversation
    {
        MessageRules::requireFeature('groups');
        $this->requirePeople($context, $people, 'user_ids');
        $this->requireCapacity(count($people) + 1);

        $conversation = DB::transaction(function () use ($context, $title, $people): Conversation {
            $conversation = Conversation::query()->create([
                'workspace' => $context->workspace,
                'type' => 'group',
                'title' => $title,
            ]);
            $conversation->members()->create(['actor' => $context->actor, 'role' => 'owner']);
            foreach ($people as $person) {
                $conversation->members()->create(['actor' => Context::encode($person)]);
            }
            GroupActivity::record($context, $conversation, 'created');

            return $conversation;
        }, 3);

        $this->realtime->signal($context->workspace, [$context->actor, ...array_map([Context::class, 'encode'], $people)], $conversation->id, 'group');

        return $conversation;
    }

    public function rename(Context $context, int $id, string $title): Conversation
    {
        [$conversation, $actors] = DB::transaction(function () use ($context, $id, $title): array {
            [$conversation] = $this->manage($context, $id);
            if ($conversation->title === $title) {
                return [$conversation, []];
            }
            $conversation->update(['title' => $title]);
            GroupActivity::record($context, $conversation, 'renamed', ['title' => $title]);

            return [$conversation, $conversation->members()->pluck('actor')->all()];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'group');

        return $conversation;
    }

    public function addMembers(Context $context, int $id, array $people): Conversation
    {
        [$conversation, $actors] = DB::transaction(function () use ($context, $id, $people): array {
            [$conversation] = $this->manage($context, $id);
            $actors = $conversation->members()->pluck('actor')->all();
            $new = array_values(array_diff(array_map([Context::class, 'encode'], $people), $actors));
            $this->requirePeople($context, array_map([Context::class, 'decode'], $new), 'user_ids');
            $this->requireCapacity(count($actors) + count($new));

            foreach ($new as $actor) {
                $conversation->members()->create([
                    'actor' => $actor,
                    'visible_after' => config('inner-threads.groups.history_for_new_members') ? 0 : $conversation->last_message_id,
                    'joined_after' => $conversation->last_message_id,
                    'delivered_through' => $conversation->last_message_id,
                    'read_through' => $conversation->last_message_id,
                ]);
            }

            if ($new !== []) {
                GroupActivity::record($context, $conversation, 'members_added', ['members' => $new]);
            }

            return [$conversation, $new === [] ? [] : [...$actors, ...$new]];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'group');

        return $conversation;
    }

    public function role(Context $context, int $id, string $person, string $role): Conversation
    {
        [$conversation, $actors] = DB::transaction(function () use ($context, $id, $person, $role): array {
            [$conversation, $own] = $this->manage($context, $id);
            abort_unless($own->role === 'owner', 403);
            $target = $conversation->members()->where('actor', Context::encode($person))->firstOrFail();

            if ($own->is($target)) {
                throw ValidationException::withMessages(['user_id' => 'Select a different member to change their role.']);
            }

            if ($target->role === $role) {
                return [$conversation, []];
            }
            $target->update(['role' => $role]);
            if ($role === 'owner') {
                $own->update(['role' => 'admin']);
            }
            $type = match ($role) {
                'owner' => 'ownership_transferred',
                'admin' => 'admin_added',
                default => 'admin_removed',
            };
            GroupActivity::record($context, $conversation, $type, ['members' => [$target->actor]]);

            return [$conversation, $conversation->members()->pluck('actor')->all()];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'group');

        return $conversation;
    }

    public function changePhoto(Context $context, int $id, ?UploadedFile $upload): Conversation
    {
        $photo = $upload ? [
            'mime_type' => $upload->getMimeType(),
            'photo' => base64_encode($upload->get()),
        ] : null;

        [$conversation, $actors] = DB::transaction(function () use ($context, $id, $photo): array {
            [$conversation] = $this->manage($context, $id);
            if ($photo !== null) {
                $image = $conversation->photo()->firstOrNew();
                $image->fill($photo);
                if (! $image->isDirty()) {
                    return [$conversation, []];
                }
                $image->key = (string) Str::uuid();
                $image->save();
            } elseif (! $conversation->photo()->delete()) {
                return [$conversation, []];
            }
            GroupActivity::record($context, $conversation, $photo !== null ? 'photo_changed' : 'photo_removed');

            return [$conversation, $conversation->members()->pluck('actor')->all()];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'group');

        return $conversation;
    }

    public function removeMember(Context $context, int $id, ?string $person): void
    {
        $actors = DB::transaction(function () use ($context, $id, $person): array {
            MessageRules::requireFeature('groups');
            [$conversation, $own] = $this->access->get($context, $id, true);
            abort_unless($conversation->type === 'group', 404);
            $leave = $person === null || $person === $context->id;

            if ($leave) {
                abort_unless(config('inner-threads.groups.allow_member_leave'), 403);
                if ($own->role === 'owner') {
                    throw ValidationException::withMessages(['user_id' => 'Transfer ownership before leaving the group.']);
                }
                $target = $own;
            } else {
                abort_unless($own->canManage(), 403);
                $target = $conversation->members()->where('actor', Context::encode($person))->firstOrFail();
                abort_if($target->role === 'owner' || ($target->role === 'admin' && $own->role !== 'owner'), 403);
            }

            $actors = $conversation->members()->pluck('actor')->all();
            $target->delete();
            GroupActivity::record($context, $conversation, $leave ? 'member_left' : 'member_removed',
                $leave ? [] : ['members' => [$target->actor]]);

            return $actors;
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'group');
    }

    public function archive(Context $context, int $id): void
    {
        $actors = DB::transaction(function () use ($context, $id): array {
            [$conversation, $own] = $this->manage($context, $id);
            abort_unless($own->role === 'owner', 403);
            $conversation->update(['archived_at' => now()]);

            return $conversation->members()->pluck('actor')->all();
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'group');
    }

    public function mute(Context $context, int $id, bool $muted): void
    {
        $this->updatePreferences($context, $id, ['muted' => $muted]);
    }

    public function archiveForMember(Context $context, int $id, bool $archived): void
    {
        $this->updatePreferences($context, $id, ['archived' => $archived]);
    }

    /** @param array<string, bool> $preferences */
    private function updatePreferences(Context $context, int $id, array $preferences): void
    {
        DB::transaction(function () use ($context, $id, $preferences): void {
            [$conversation, $own] = $this->access->get($context, $id, true);
            foreach ($preferences as $name => $value) {
                if ($own->{$name} && ! $value) {
                    $own->notification_suppressed_through = max(
                        $own->notification_suppressed_through,
                        $conversation->last_message_id,
                    );
                }
            }
            $own->update($preferences);
        }, 3);
        $this->realtime->signal($context->workspace, [$context->actor], $id, 'preferences');
    }

    /** @return array{Conversation, Membership} */
    private function manage(Context $context, int $id): array
    {
        MessageRules::requireFeature('groups');
        [$conversation, $own] = $this->access->get($context, $id, true);
        abort_unless($conversation->type === 'group', 404);
        abort_unless($own->canManage(), 403);

        return [$conversation, $own];
    }

    private function directPair(Context $context, string $person): array
    {
        if ($person !== $context->id) {
            $this->requirePeople($context, [$person], 'user_id');
        }
        $participants = [$context->actor, Context::encode($person)];
        sort($participants, SORT_STRING);

        return [array_unique($participants), hash('sha256', implode(':', $participants))];
    }

    private function requirePeople(Context $context, array $people, string $field): void
    {
        $profiles = $this->contacts->profiles($context, $people);
        foreach ($people as $id) {
            if ($id === $context->id || ! isset($profiles[$id]) || (string) $profiles[$id]['id'] !== $id) {
                throw ValidationException::withMessages([$field => 'One or more people cannot be contacted.']);
            }
        }
    }

    private function requireCapacity(int $members): void
    {
        $limit = max(2, min(200, (int) config('inner-threads.groups.max_members')));
        if ($members > $limit) {
            throw ValidationException::withMessages(['user_ids' => "This group can have at most {$limit} members."]);
        }
    }
}
