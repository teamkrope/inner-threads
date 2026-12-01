<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Contracts\UserDirectory;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Models\Message;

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

        $latestQuery = $this->visibleMessages($context)->whereIn('inner_threads_messages.conversation_id', $conversations->modelKeys());
        $messageId = $latestQuery->getGrammar()->wrap('inner_threads_messages.id');
        $latestIds = $latestQuery->groupBy('inner_threads_messages.conversation_id')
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
                'title' => $chat->type === 'direct' ? ($profile['name'] ?? __('inner-threads::widget.unknown_user')) : $chat->title,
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
            ->join('inner_threads_conversations', 'inner_threads_conversations.id', '=', 'inner_threads_messages.conversation_id')
            ->where('inner_threads_conversations.workspace', $context->workspace)
            ->whereNull('inner_threads_conversations.archived_at')
            ->whereNull('inner_threads_messages.deleted_at')
            ->where('inner_threads_messages.sender', '!=', $context->actor)
            ->whereColumn('inner_threads_messages.id', '>', 'own.read_through')
            ->when($conversation !== null, fn (Builder $query) => $query->where('inner_threads_messages.conversation_id', $conversation))
            ->groupBy('inner_threads_messages.conversation_id')
            ->select('inner_threads_messages.conversation_id')->selectRaw('COUNT(*) as count')
            ->pluck('count', 'conversation_id');
    }

    private function visibleMessages(Context $context): Builder
    {
        return DB::table('inner_threads_messages')->join('inner_threads_memberships as own', 'own.conversation_id', '=', 'inner_threads_messages.conversation_id')
            ->where('own.actor', $context->actor)
            ->whereColumn('inner_threads_messages.id', '>', 'own.visible_after')
            ->whereNotExists(fn (Builder $hidden) => $hidden->from('inner_threads_hidden_messages')
                ->whereColumn('message_id', 'inner_threads_messages.id')->where('actor', $context->actor));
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

        return mb_substr($this->cipher->read($message) ?? __('inner-threads::widget.attachment'), 0, 140);
    }
}
