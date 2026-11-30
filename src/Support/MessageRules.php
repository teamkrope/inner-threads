<?php

declare(strict_types=1);

namespace Unknown017\Messages\Support;

use Unknown017\Messages\Models\Message;

final class MessageRules
{
    public static function enabled(string $feature): bool
    {
        return (bool) config("unknown017-messages.features.{$feature}");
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

    public static function canDelete(Message $message, string $actor): bool
    {
        return self::enabled('delete_for_all')
            && self::canChange($message, $actor, 'delete_window_minutes');
    }

    private static function canChange(Message $message, string $actor, string $key): bool
    {
        $minutes = config("unknown017-messages.messages.{$key}");

        return $message->deleted_at === null && $message->sender === $actor
            && ($minutes === null || now()->lte($message->created_at->copy()->addMinutes((int) $minutes)));
    }
}
