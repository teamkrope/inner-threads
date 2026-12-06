<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Carbon\CarbonInterface;
use TeamKrope\InnerThreads\Models\Message;

final class MessageRules
{
    public const MAX_DELETE_BATCH = 100;

    public const MAX_DELIVERY_BATCH = 60;

    private const MAX_DELETE_MINUTES = 3600;

    public static function enabled(string $feature): bool
    {
        return (bool) config("inner-threads.features.{$feature}");
    }

    public static function requireFeature(string $feature): void
    {
        abort_unless(self::enabled($feature), 404);
    }

    public static function canEdit(Message $message, string $actor): bool
    {
        return self::enabled('editing')
            && $message->body !== null
            && self::canChange($message, $actor, 'edit_window_minutes');
    }

    public static function deleteExpiresAt(Message $message, string $actor): ?CarbonInterface
    {
        if (! self::enabled('delete_for_all') || $message->group_event !== null || $message->deleted_at !== null || $message->sender !== $actor) {
            return null;
        }

        $minutes = (int) (config('inner-threads.messages.delete_window_minutes') ?? self::MAX_DELETE_MINUTES);
        $minutes = max(0, min($minutes, self::MAX_DELETE_MINUTES));
        $created = $message->created_at;

        return $created->copy()->setTimestamp($created->getTimestamp() + $minutes * 60);
    }

    private static function canChange(Message $message, string $actor, string $key): bool
    {
        $minutes = config("inner-threads.messages.{$key}");

        return $message->deleted_at === null && $message->sender === $actor
            && ($minutes === null || now()->lte($message->created_at->copy()->addMinutes((int) $minutes)));
    }
}
