<?php

declare(strict_types=1);

use TeamKrope\InnerThreads\Support\EloquentDirectory;

return [
    'enabled' => true,

    'routing' => [
        'prefix' => 'inner-threads/api/v1',
        'middleware' => ['web', 'auth'],
        'read_throttle' => 'throttle:180,1,inner-threads-read',
        'write_throttle' => 'throttle:60,1,inner-threads-write',
        'send_throttle' => 'throttle:30,1,inner-threads-send',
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

    // Accept the original environment names so an existing install can read its messages.
    'encryption' => [
        'enabled' => env('INNER_THREADS_ENCRYPTION_ENABLED', env('MESSAGES_ENCRYPTION_ENABLED', true)),
        'key' => env('INNER_THREADS_ENCRYPTION_KEY', env('MESSAGES_ENCRYPTION_KEY')), // Dedicated key or fall back to APP_KEY.
        'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('INNER_THREADS_ENCRYPTION_PREVIOUS_KEYS', env('MESSAGES_ENCRYPTION_PREVIOUS_KEYS', '')))))),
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
        'directory' => 'inner-threads',
        'max_files' => 4,
        'max_kilobytes' => 10240,
        'allowed_mime_types' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'],
        'image_preview' => true,
    ],

    'realtime' => [
        'enabled' => env('INNER_THREADS_REALTIME_ENABLED', env('MESSAGES_REALTIME_ENABLED', false)),
        'namespace' => env('INNER_THREADS_REALTIME_NAMESPACE', env('MESSAGES_REALTIME_NAMESPACE')), // Defaults to a hash derived from APP_KEY.
        'guards' => [],
        'poll_interval_ms' => 12000,
        'heartbeat_interval_ms' => 45000,
    ],

    'widget' => [
        'asset_path' => 'vendor/inner-threads',
        'mode' => 'floating',
        'side' => 'right',
        'theme' => 'light',
        'accent' => '#137a66',
        'brand' => 'Inner Threads',
    ],
];
