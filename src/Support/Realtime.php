<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Broadcast;
use RuntimeException;
use Throwable;
use TeamKrope\InnerThreads\Events\ConversationChanged;

final class Realtime
{
    public static function channel(string $workspace, string $actor): string
    {
        $key = config('inner-threads.realtime.namespace') ?: config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Set INNER_THREADS_REALTIME_NAMESPACE or APP_KEY to enable the Inner Threads broadcaster.');
        }

        return 'inner-threads.'.hash_hmac('sha256', $workspace.':'.$actor, $key);
    }

    public static function register(): void
    {
        $guards = config('inner-threads.realtime.guards', []);
        Broadcast::channel(
            'inner-threads.{recipient}',
            static function (Authenticatable $user, string $recipient): bool {
                $context = Context::fromRequest(request(), $user);

                return hash_equals(
                    self::channel($context->workspace, $context->actor),
                    "inner-threads.{$recipient}",
                );
            },
            $guards ? ['guards' => $guards] : [],
        );
    }

    /**
     * @param list<string> $actors
     * @param list<int> $messages
     */
    public function signal(string $workspace, array $actors, int $conversation, string $kind, ?int $message = null, array $messages = []): void
    {
        if (! config('inner-threads.realtime.enabled') || $actors === []) {
            return;
        }

        try {
            $channels = array_map(
                fn (string $actor): PrivateChannel => new PrivateChannel(self::channel($workspace, $actor)),
                array_values(array_unique($actors)),
            );
            foreach (array_chunk($channels, 100) as $batch) {
                event(new ConversationChanged($batch, $conversation, $kind, $message, $messages));
            }
        } catch (Throwable $exception) {
            // The database write has committed; clients can recover by polling.
            report($exception);
        }
    }
}
