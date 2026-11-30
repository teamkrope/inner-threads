<?php

declare(strict_types=1);

namespace Unknown017\Messages\Support;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Broadcast;
use RuntimeException;
use Throwable;
use Unknown017\Messages\Events\ConversationChanged;

final class Realtime
{
    public static function channel(string $workspace, string $actor): string
    {
        $key = config('unknown017-messages.realtime.namespace') ?: config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Set MESSAGES_REALTIME_NAMESPACE or APP_KEY to enable the Messages broadcaster.');
        }

        return 'unknown017.messages.'.hash_hmac('sha256', $workspace.':'.$actor, $key);
    }

    public static function register(): void
    {
        $guards = config('unknown017-messages.realtime.guards', []);
        Broadcast::channel(
            'unknown017.messages.{recipient}',
            static function (Authenticatable $user, string $recipient): bool {
                $context = Context::fromRequest(request(), $user);

                return hash_equals(
                    self::channel($context->workspace, $context->actor),
                    "unknown017.messages.{$recipient}",
                );
            },
            $guards ? ['guards' => $guards] : [],
        );
    }

    /** @param list<string> $actors */
    public function signal(string $workspace, array $actors, int $conversation, string $kind, ?int $message = null): void
    {
        if (! config('unknown017-messages.realtime.enabled') || $actors === []) {
            return;
        }

        try {
            $channels = array_map(
                fn (string $actor): PrivateChannel => new PrivateChannel(self::channel($workspace, $actor)),
                array_values(array_unique($actors)),
            );
            foreach (array_chunk($channels, 100) as $batch) {
                event(new ConversationChanged($batch, $conversation, $kind, $message));
            }
        } catch (Throwable $exception) {
            // The database write has committed; clients can recover by polling.
            report($exception);
        }
    }
}
