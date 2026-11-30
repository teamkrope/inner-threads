<?php

declare(strict_types=1);

namespace Unknown017\Messages\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Unknown017\Messages\Contracts\UserDirectory;
use Unknown017\Messages\Models\Conversation;
use Unknown017\Messages\Models\Membership;
use Unknown017\Messages\Models\Message;

final class ConversationView
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly BodyCipher $cipher,
    ) {}

    public function inbox(Context $context, Collection $conversations): array
    {
        $counts = $this->unreadCounts($context);
        $rows = $this->rows($context, $conversations, $counts);

        return ['conversations' => $rows, 'unread_total' => (int) $counts->sum()];
    }

    public function detail(Context $context, Conversation $conversation): array
    {
        $counts = $this->unreadCounts($context, $conversation->id);

        return $this->rows($context, new Collection([$conversation]), $counts, true)[0];
    }

    private function rows(Context $context, Collection $conversations, $counts, bool $detail = false): array
    {
        if ($conversations->isEmpty()) {
            return [];
        }

        $conversations->load('members');
        $profileIds = $conversations->flatMap(fn (Conversation $chat) => $chat->members->pluck('actor'))
            ->uniqueStrict()->map([Context::class, 'decode'])->values()->all();
        $profiles = $this->directory->profiles($context, $profileIds);

        $latestQuery = $this->visibleMessages($context)->whereIn('u017_messages.conversation_id', $conversations->modelKeys());
        $messageId = $latestQuery->getGrammar()->wrap('u017_messages.id');
        $latestIds = $latestQuery->groupBy('u017_messages.conversation_id')
            ->selectRaw("MAX({$messageId}) as latest_id")->pluck('latest_id');
        $latest = Message::query()->whereKey($latestIds->all())->get()->keyBy('conversation_id');

        return $conversations->map(function (Conversation $chat) use ($context, $profiles, $counts, $latest, $detail): array {
            $own = $chat->members->first(fn (Membership $member): bool => $member->actor === $context->actor);
            $peer = $chat->type === 'direct' ? $chat->members->first(fn (Membership $member): bool => $member->actor !== $context->actor) : null;
            $profile = $peer ? $this->profile($profiles, $peer->actor) : null;
            $message = $latest->get($chat->id);
            $result = [
                'id' => $chat->id,
                'type' => $chat->type,
                'title' => $chat->type === 'direct' ? ($profile['name'] ?? __('unknown017-messages::widget.unknown_user')) : $chat->title,
                'avatar_url' => $profile['avatar_url'] ?? null,
                'member_count' => $chat->members->count(),
                'role' => $own?->role,
                'can_manage' => $chat->type === 'group' && MessageRules::enabled('groups') && ($own?->canManage() ?? false),
                'muted' => $own?->muted ?? false,
                'unread_count' => (int) $counts->get($chat->id, 0),
                'read_through' => $own?->read_through ?? 0,
                'latest' => $message ? [
                    'id' => $message->id,
                    'text' => $this->preview($message),
                    'is_mine' => $message->sender === $context->actor,
                    'created_at' => $message->created_at->toISOString(),
                ] : null,
            ];

            if ($detail) {
                $result['members'] = $chat->members->map(fn (Membership $member): array => [
                    ...$this->profile($profiles, $member->actor),
                    'role' => $member->role,
                    'is_me' => $member->actor === $context->actor,
                ])->values()->all();
            }

            return $result;
        })->all();
    }

    private function unreadCounts(Context $context, ?int $conversation = null): \Illuminate\Support\Collection
    {
        return $this->visibleMessages($context)
            ->join('u017_conversations', 'u017_conversations.id', '=', 'u017_messages.conversation_id')
            ->where('u017_conversations.workspace', $context->workspace)
            ->whereNull('u017_conversations.archived_at')
            ->whereNull('u017_messages.deleted_at')
            ->where('u017_messages.sender', '!=', $context->actor)
            ->whereColumn('u017_messages.id', '>', 'own.read_through')
            ->when($conversation !== null, fn (Builder $query) => $query->where('u017_messages.conversation_id', $conversation))
            ->groupBy('u017_messages.conversation_id')
            ->select('u017_messages.conversation_id')->selectRaw('COUNT(*) as count')
            ->pluck('count', 'conversation_id');
    }

    private function visibleMessages(Context $context): Builder
    {
        return DB::table('u017_messages')->join('u017_memberships as own', 'own.conversation_id', '=', 'u017_messages.conversation_id')
            ->where('own.actor', $context->actor)
            ->whereColumn('u017_messages.id', '>', 'own.visible_after')
            ->whereNotExists(fn (Builder $hidden) => $hidden->from('u017_hidden_messages')
                ->whereColumn('message_id', 'u017_messages.id')->where('actor', $context->actor));
    }

    private function profile(array $profiles, string $actor): array
    {
        $id = Context::decode($actor);

        return $profiles[$id] ?? ['id' => $id, 'name' => __('unknown017-messages::widget.unknown_user'), 'avatar_url' => null];
    }

    private function preview(Message $message): string
    {
        if ($message->deleted_at !== null) {
            return __('unknown017-messages::widget.message_deleted');
        }

        return mb_substr($this->cipher->read($message) ?? __('unknown017-messages::widget.attachment'), 0, 140);
    }
}
