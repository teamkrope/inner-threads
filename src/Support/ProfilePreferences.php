<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Contracts\UserDirectory;

final class ProfilePreferences
{
    public const MAX_PHOTO_KILOBYTES = 40;

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly ConversationAccess $access,
        private readonly ContactVisibility $contacts,
    ) {}

    public function current(Context $context): array
    {
        $row = $this->table($context)->where('actor', $context->actor)
            ->first(['theme', 'notifications_muted', 'photo_key']);
        $user = $this->directory->profiles($context, [$context->id])[$context->id] ?? [
            'id' => $context->id,
            'name' => (string) ($context->viewer->name ?? __('inner-threads::widget.you')),
            'avatar_url' => null,
        ];
        if ($row?->photo_key !== null) {
            $user['avatar_url'] = $this->url($row->photo_key);
        }

        return [
            'user' => $user,
            'profile' => [
                'theme' => $row?->theme,
                'notifications_muted' => (bool) $row?->notifications_muted,
                'has_photo' => $row?->photo_key !== null,
            ],
        ];
    }

    public function notificationPreferences(Context $context): ?object
    {
        return $this->table($context)->where('actor', $context->actor)
            ->first(['notifications_muted', 'notification_suppressed_through']);
    }

    public function update(Context $context, array $changes): void
    {
        $key = ['workspace' => $context->workspace, 'actor' => $context->actor];
        if (! array_key_exists('notifications_muted', $changes)) {
            DB::table('tkit_user_preferences')->upsert([[...$key, ...$changes]],
                ['workspace', 'actor'], array_keys($changes));

            return;
        }

        DB::transaction(function () use ($context, $key, $changes): void {
            DB::table('tkit_user_preferences')->insertOrIgnore($key);
            $settings = $this->table($context)->where('actor', $context->actor);
            $row = (clone $settings)->lockForUpdate()->first(['notifications_muted', 'notification_suppressed_through']);
            if ($row->notifications_muted && ! $changes['notifications_muted']) {
                $changes['notification_suppressed_through'] = max(
                    $row->notification_suppressed_through,
                    (int) $this->access->inbox($context)->max('last_message_id'),
                );
            }
            $settings->update($changes);
        }, 3);
    }

    public function profiles(Context $context, array $ids): array
    {
        return $this->withPhotos($context, $this->directory->profiles($context, $ids));
    }

    public function withPhotos(Context $context, array $people): array
    {
        if ($people === []) {
            return [];
        }
        $actors = array_map(fn (array $person): string => Context::encode((string) $person['id']), $people);
        $keys = $this->table($context)->whereIn('actor', $actors)->whereNotNull('photo_key')->pluck('photo_key', 'actor');
        foreach ($actors as $index => $actor) {
            if ($key = $keys->get($actor)) {
                $people[$index]['avatar_url'] = $this->url($key);
            }
        }

        return $people;
    }

    public function photo(Context $context, string $key): object
    {
        $photo = $this->table($context)->where('photo_key', $key)->first(['actor', 'photo_type', 'photo']);
        abort_unless($photo !== null, 404);
        if ($photo->actor !== $context->actor) {
            $owner = Context::decode($photo->actor);
            $profiles = $this->directory->profiles($context, [$owner]);
            abort_unless(isset($profiles[$owner]), 404);
            if (ContactVisibility::enabled() && ! isset($this->contacts->filterProfiles($context, $profiles)[$owner])) {
                $sharesChat = $this->access->inbox($context, null)
                    ->where(fn (EloquentBuilder $chats) => $chats->where('type', 'group')->orWhere('last_message_id', '>', 0))
                    ->whereHas('members', fn (EloquentBuilder $members) => $members->where('actor', $photo->actor))
                    ->exists();
                abort_unless($sharesChat, 404);
            }
        }

        return $photo;
    }

    private function table(Context $context): Builder
    {
        return DB::table('tkit_user_preferences')->where('workspace', $context->workspace);
    }

    private function url(string $key): string
    {
        return route('inner-threads.profile.photo.show', ['key' => $key], false);
    }
}
