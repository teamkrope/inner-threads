<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Models\Message;

final class ConversationView
{
    public function __construct(
        private readonly ProfilePreferences $preferences,
        private readonly BodyCipher $cipher,
        private readonly ConversationAccess $access,
        private readonly ContactVisibility $contacts,
    ) {}

    public function inbox(
        Context $context, Collection $conversations, bool $archived = false,
        bool $notifications = false, ?int $after = null, bool $syncUnread = false, bool $syncDelivery = false,
    ): array {
        $summary = $this->unreadSummary($context, notificationAfter: $notifications ? $after : null, delivery: $syncDelivery && ! $archived);
        $counts = $summary->pluck('count', 'conversation_id');
        $scope = $archived ? $this->unreadSummary($context, archived: true, delivery: $syncDelivery) : $summary;
        $scopeCounts = $scope->pluck('count', 'conversation_id');

        return [
            'conversations' => $this->rows($context, $conversations, $scopeCounts),
            'unread_total' => (int) $counts->sum(),
            ...($syncUnread ? ['unread_counts' => (object) $scopeCounts->map(fn ($count): int => (int) $count)->all()] : []),
            ...($syncDelivery ? [
                'pending_delivery' => $scope->pluck('delivery_id')->filter()->sortDesc()->take(MessageRules::MAX_DELIVERY_BATCH)
                    ->map(fn ($id): int => (int) $id)->values()->all(),
            ] : []),
            ...($notifications ? [
                'notification_cursor' => (int) $conversations->first()?->last_message_id,
                'notifications' => $summary->filter(fn ($row): bool => ! empty($row->notification_id))
                    ->map(fn ($row): array => [
                        'conversation_id' => (int) $row->conversation_id,
                        'message_id' => (int) $row->notification_id,
                    ])->values()->all(),
            ] : []),
        ];
    }

    public function detail(Context $context, Conversation $conversation): array
    {
        $counts = $this->unreadSummary($context, $conversation->id, archived: null)->pluck('count', 'conversation_id');

        return $this->rows($context, new Collection([$conversation]), $counts, true)[0];
    }

    private function rows(Context $context, Collection $conversations, $counts, bool $detail = false): array
    {
        if ($conversations->isEmpty()) {
            return [];
        }

        $conversations->load(['members', 'photo:conversation_id,key']);
        $profileIds = $conversations->flatMap(fn (Conversation $chat) => $chat->members->pluck('actor'))
            ->uniqueStrict()->map([Context::class, 'decode'])->values()->all();
        $profiles = $this->preferences->profiles($context, $profileIds);

        if (! $detail && ContactVisibility::enabled()) {
            $emptyPeers = $conversations->filter(fn (Conversation $chat): bool => $chat->type === 'direct' && ! $chat->last_message_id)
                ->mapWithKeys(function (Conversation $chat) use ($context): array {
                    $peer = $chat->members->firstWhere('actor', '!==', $context->actor);

                    return $peer ? [$chat->id => Context::decode($peer->actor)] : [];
                });
            $contactable = $this->contacts->filterProfiles($context, array_intersect_key($profiles, array_fill_keys($emptyPeers->all(), true)));
            $conversations = $conversations->reject(fn (Conversation $chat): bool =>
                $emptyPeers->has($chat->id) && ! isset($contactable[$emptyPeers[$chat->id]]))->values();
        }

        $latestQuery = Message::query()->select('tkit_messages.id')
            ->whereColumn('tkit_messages.conversation_id', 'own.conversation_id')
            ->whereColumn('tkit_messages.id', '>', 'own.visible_after')
            ->notHiddenFor($context->actor)
            ->orderByDesc('tkit_messages.id')->limit(1);
        $latestIds = DB::table('tkit_memberships as own')->where('own.actor', $context->actor)
            ->whereIn('own.conversation_id', $conversations->modelKeys())
            ->selectSub($latestQuery, 'latest_id')->pluck('latest_id')->filter();
        $latest = Message::query()->whereKey($latestIds->all())->get()->keyBy('conversation_id');
        $activityIds = $latest->filter(fn (Message $message): bool => $message->group_event !== null)
            ->flatMap(fn (Message $message): array => [$message->sender, ...($message->group_event['members'] ?? [])])
            ->uniqueStrict()->map([Context::class, 'decode'])->diff(array_keys($profiles))->values()->all();
        if ($activityIds !== []) {
            $profiles += $this->preferences->profiles($context, $activityIds);
        }

        return $conversations->map(function (Conversation $chat) use ($context, $profiles, $counts, $latest, $detail): array {
            $own = $chat->members->first(fn (Membership $member): bool => $member->actor === $context->actor);
            $peer = $chat->type === 'direct' ? $chat->members->first(fn (Membership $member): bool => $member->actor !== $context->actor) : null;
            $self = $chat->type === 'direct' && $peer === null;
            $profile = $peer ? $this->profile($profiles, $peer->actor) : ($self ? $this->profile($profiles, $context->actor) : null);
            $title = $chat->type === 'direct' ? $profile['name'] : $chat->title;
            if ($self) {
                $title = __('inner-threads::widget.self_title', ['name' => $title]);
            }
            $message = $latest->get($chat->id);
            $voice = $message?->is_voice && $message->deleted_at === null;
            $result = [
                'id' => $chat->id,
                'type' => $chat->type,
                'title' => $title,
                'is_self' => $self,
                ...($peer ? ['peer_id' => Context::decode($peer->actor)] : []),
                'avatar_url' => MessageRules::enabled('groups') && $chat->photo
                    ? $chat->photo->url() : ($profile['avatar_url'] ?? null),
                'member_count' => $chat->members->count(),
                'role' => $own?->role,
                'can_manage' => $chat->type === 'group' && MessageRules::enabled('groups') && ($own?->canManage() ?? false),
                'muted' => $own?->muted ?? false,
                'archived' => $own?->archived ?? false,
                'unread_count' => (int) $counts->get($chat->id, 0),
                'read_through' => $own?->read_through ?? 0,
                'latest' => $message ? [
                    'id' => $message->id,
                    'text' => $message->group_event !== null
                        ? GroupActivity::text($context, $message, $profiles) : $this->preview($message),
                    'is_mine' => $message->sender === $context->actor,
                    'is_voice' => $voice,
                    ...($voice ? ['voice_duration_ms' => $message->voice_metadata['duration_ms'] ?? null] : []),
                    'created_at' => $message->created_at->toISOString(),
                ] : null,
            ];

            if ($detail) {
                $result['delivered_through'] = $own?->delivered_through ?? 0;
                $restricted = $chat->type === 'group' && ContactVisibility::enabled();
                $contacts = $restricted ? $this->contacts->filterProfiles($context, $profiles) : [];
                $result['members'] = $chat->members->map(fn (Membership $member): array => [
                    ...$this->profile($profiles, $member->actor),
                    'role' => $member->role,
                    'is_me' => $member->actor === $context->actor,
                    ...($restricted ? ['can_contact' => isset($contacts[Context::decode($member->actor)])] : []),
                ])->values()->all();
            }

            return $result;
        })->all();
    }

    private function unreadSummary(
        Context $context, ?int $conversation = null, ?bool $archived = false, ?int $notificationAfter = null, bool $delivery = false,
    ): \Illuminate\Support\Collection
    {
        $summary = $this->access->unreadMessages($context, $archived)
            ->when($conversation !== null, fn (Builder $query) => $query->where('tkit_messages.conversation_id', $conversation))
            ->groupBy('tkit_messages.conversation_id')
            ->select('tkit_messages.conversation_id')->selectRaw('COUNT(*) as count');
        if ($delivery) {
            $summary->selectRaw('MAX(CASE WHEN tkit_messages.id > own.delivered_through THEN tkit_messages.id END) as delivery_id');
        }
        if ($notificationAfter !== null) {
            $summary->selectRaw(
                'MAX(CASE WHEN NOT own.muted AND tkit_messages.id > own.notification_suppressed_through AND tkit_messages.id > ?
                    THEN tkit_messages.id END) as notification_id',
                [$notificationAfter],
            );
        }

        return $summary->get();
    }

    private function profile(array $profiles, string $actor): array
    {
        $id = Context::decode($actor);

        return $profiles[$id] ?? ['id' => $id, 'name' => __('inner-threads::widget.unknown_user'), 'avatar_url' => null];
    }

    private function preview(Message $message): string
    {
        if ($message->deleted_at !== null) {
            return __('inner-threads::widget.message_deleted');
        }

        return mb_substr($this->cipher->read($message) ?? $message->attachmentLabel(), 0, 140);
    }
}
