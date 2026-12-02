<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Models\Message;

final class ConversationAccess
{
    public function inbox(Context $context, ?bool $archived = false): Builder
    {
        return Conversation::query()->where('workspace', $context->workspace)
            ->whereNull('archived_at')
            ->whereHas('members', fn (Builder $query) => $query->where('actor', $context->actor)
                ->when($archived !== null, fn (Builder $query) => $query->where('archived', $archived)));
    }

    /** @return array{Conversation, Membership} */
    public function get(Context $context, int $id, bool $lock = false): array
    {
        $conversation = $this->inbox($context, null)->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($id);
        $membership = $conversation->members()->where('actor', $context->actor)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();

        return [$conversation, $membership];
    }

    public function unreadMessages(Context $context, ?bool $archived = false): QueryBuilder
    {
        return DB::table('tkit_messages')
            ->join('tkit_memberships as own', 'own.conversation_id', '=', 'tkit_messages.conversation_id')
            ->join('tkit_conversations', 'tkit_conversations.id', '=', 'tkit_messages.conversation_id')
            ->where('own.actor', $context->actor)
            ->where('tkit_conversations.workspace', $context->workspace)
            ->whereNull('tkit_conversations.archived_at')
            ->whereColumn('tkit_messages.id', '>', 'own.visible_after')
            ->whereColumn('tkit_messages.id', '>', 'own.read_through')
            ->whereNull('tkit_messages.deleted_at')
            ->where('tkit_messages.sender', '!=', $context->actor)
            ->whereNotExists(fn (QueryBuilder $hidden) => $hidden->from('tkit_hidden_messages')
                ->whereColumn('message_id', 'tkit_messages.id')->where('actor', $context->actor))
            ->when($archived !== null, fn (QueryBuilder $query) => $query->where('own.archived', $archived));
    }

    public function starred(Context $context): Builder
    {
        return Message::query()
            ->join('tkit_starred_messages as stars', 'stars.message_id', '=', 'tkit_messages.id')
            ->join('tkit_memberships as membership', 'membership.id', '=', 'stars.membership_id')
            ->join('tkit_conversations as chat', 'chat.id', '=', 'tkit_messages.conversation_id')
            ->leftJoin('tkit_memberships as peer', fn ($join) => $join
                ->on('peer.conversation_id', '=', 'chat.id')->where('chat.type', 'direct')
                ->where('peer.actor', '!=', $context->actor))
            ->where('membership.actor', $context->actor)
            ->whereColumn('membership.conversation_id', 'chat.id')
            ->where('chat.workspace', $context->workspace)->whereNull('chat.archived_at')
            ->whereColumn('tkit_messages.id', '>', 'membership.visible_after')
            ->whereNull('tkit_messages.deleted_at')->notHiddenFor($context->actor)
            ->select('tkit_messages.*', 'chat.title as conversation_title', 'peer.actor as conversation_peer');
    }

    public function history(Membership $membership, bool $includeHidden = false): Builder
    {
        return Message::query()->where('conversation_id', $membership->conversation_id)
            ->where('id', '>', $membership->visible_after)
            ->when(! $includeHidden, fn (Builder $query) => $query->notHiddenFor($membership->actor));
    }

    public function message(Membership $membership, int $id): Message
    {
        return $this->history($membership)->findOrFail($id);
    }
}
