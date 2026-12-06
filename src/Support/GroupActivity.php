<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Message;

final class GroupActivity
{
    public static function record(Context $context, Conversation $conversation, string $type, array $details = []): void
    {
        $event = $conversation->messages()->create([
            'sender' => $context->actor,
            'group_event' => ['type' => $type, ...$details],
        ]);

        $conversation->update(['last_message_id' => $event->id]);
    }

    public static function text(Context $context, Message $message, array $profiles): string
    {
        $event = $message->group_event;
        $name = fn (string $actor): string => $profiles[Context::decode($actor)]['name']
            ?? __('inner-threads::widget.unknown_user');
        $members = array_map(fn (string $actor): string => $actor === $context->actor
            ? __('inner-threads::widget.activity_you')
            : $name($actor), $event['members'] ?? []);

        return __('inner-threads::widget.group_activity_'.$event['type'], [
            'actor' => $message->sender === $context->actor ? __('inner-threads::widget.you') : $name($message->sender),
            'members' => implode(', ', $members),
            'title' => $event['title'] ?? '',
        ]);
    }
}
