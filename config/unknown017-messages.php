<?php

declare(strict_types=1);

use Unknown017\Messages\Support\EloquentDirectory;

return [
    'enabled' => true,

    'routing' => [
        'prefix' => 'messages/api/v1',
        'middleware' => ['web', 'auth'],
        'read_throttle' => 'throttle:180,1,unknown017-read',
        'write_throttle' => 'throttle:60,1,unknown017-write',
        'send_throttle' => 'throttle:30,1,unknown017-send',
    ],

    'directory' => EloquentDirectory::class,
    'users' => [
        'model' => null, // Defaults to the authenticated Eloquent model.
        'id_column' => null,
        'name_column' => 'name',
        'avatar_column' => null,
        'active_column' => null,
        'active_value' => true,
        'workspace' => 'default', // Scoped apps should supply their own UserDirectory.
    ],

    'encryption' => [
        'enabled' => env('MESSAGES_ENCRYPTION_ENABLED', true),
        'key' => env('MESSAGES_ENCRYPTION_KEY'), // Dedicated key or fall back to APP_KEY.
        'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('MESSAGES_ENCRYPTION_PREVIOUS_KEYS', ''))))),
    ],

    'features' => [
        'groups' => true,
        'search' => true,
        'attachments' => true,
        'replies' => true,
        'mentions' => true,
        'reactions' => true,
        'editing' => true,
        'delete_for_me' => true,
        'delete_for_all' => true,
        'receipts' => true,
        'browser_notifications' => false,
    ],

    'groups' => [
        'max_members' => 50,
        'history_for_new_members' => false,
        'allow_member_leave' => true,
    ],

    'messages' => [
        'max_length' => 4000,
        'edit_window_minutes' => 30, // null means unlimited.
        'delete_window_minutes' => 30,
        'page_size' => 40,
        'inbox_page_size' => 24,
        'reactions' => ['👍', '❤️', '😂', '😮', '😢', '🎉'],
    ],

    'search' => [
        'results_limit' => 20,
        'message_scan_limit' => 300,
    ],

    'attachments' => [
        'disk' => 'local', // Use a disk without public access.
        'directory' => 'unknown017-messages',
        'max_files' => 4,
        'max_kilobytes' => 10240,
        'allowed_mime_types' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'],
        'image_preview' => true,
    ],

    'realtime' => [
        'enabled' => env('MESSAGES_REALTIME_ENABLED', false),
        'namespace' => env('MESSAGES_REALTIME_NAMESPACE'), // Defaults to a hash derived from APP_KEY.
        'guards' => [],
        'poll_interval_ms' => 12000,
        'heartbeat_interval_ms' => 45000,
    ],

    'widget' => [
        'asset_path' => 'vendor/unknown017-messages',
        'mode' => 'floating',
        'side' => 'right',
        'theme' => 'light',
        'accent' => '#137a66',
        'brand' => 'Messages',
    ],
];
