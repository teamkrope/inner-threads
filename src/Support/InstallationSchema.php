<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

final class InstallationSchema
{
    public const TABLES = [
        'tkit_starred_messages', 'tkit_receipt_events', 'tkit_link_previews', 'tkit_user_preferences',
        'tkit_group_photos', 'tkit_hidden_messages', 'tkit_reactions', 'tkit_attachments', 'tkit_messages',
        'tkit_memberships', 'tkit_conversations',
    ];

    public const ATTACHMENTS = ['tkit_attachments', 'inner_threads_attachments', 'u017_attachments'];

    public static function ownedTables(): array
    {
        $tables = self::TABLES;
        foreach (['inner_threads_', 'u017_'] as $prefix) {
            foreach (['hidden_messages', 'reactions', 'attachments', 'messages', 'memberships', 'conversations'] as $suffix) {
                $tables[] = $prefix.$suffix;
            }
        }

        return $tables;
    }

    public static function migrationNames(): array
    {
        $files = glob(__DIR__.'/../../database/migrations/*.php');

        return array_map(fn (string $file): string => basename($file, '.php'), $files ?: []);
    }

    public static function ledger(): string
    {
        $config = config('database.migrations', 'migrations');

        return is_array($config) ? $config['table'] : $config;
    }
}
