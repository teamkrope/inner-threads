<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class ConversationChanged implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    public const NAME = 'inner-threads.changed';

    /**
     * @param list<PrivateChannel> $channels
     * @param list<int> $messages
     */
    public function __construct(
        private readonly array $channels,
        private readonly int $conversation,
        private readonly string $kind,
        private readonly ?int $message,
        private readonly array $messages = [],
    ) {}

    public function broadcastOn(): array
    {
        return $this->channels;
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversation,
            'kind' => $this->kind,
            'message_id' => $this->message,
            ...($this->messages === [] ? [] : ['message_ids' => $this->messages]),
        ];
    }
}
