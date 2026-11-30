<?php

declare(strict_types=1);

namespace Unknown017\Messages\Support;

use Illuminate\Database\Eloquent\Builder;
use Unknown017\Messages\Models\Conversation;
use Unknown017\Messages\Models\Membership;
use Unknown017\Messages\Models\Message;

final class ConversationAccess
{
    public function inbox(Context $context): Builder
    {
        return Conversation::query()->where('workspace', $context->workspace)
            ->whereNull('archived_at')
            ->whereHas('members', fn (Builder $query) => $query->where('actor', $context->actor));
    }

    /** @return array{Conversation, Membership} */
    public function get(Context $context, int $id, bool $lock = false): array
    {
        $conversation = $this->inbox($context)->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($id);
        $membership = $conversation->members()->where('actor', $context->actor)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();

        return [$conversation, $membership];
    }

    public function history(Membership $membership): Builder
    {
        return Message::query()->where('conversation_id', $membership->conversation_id)
            ->where('id', '>', $membership->visible_after)
            ->notHiddenFor($membership->actor);
    }

    public function message(Membership $membership, int $id): Message
    {
        return $this->history($membership)->findOrFail($id);
    }
}
