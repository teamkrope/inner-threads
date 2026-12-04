<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AssetController
{
    private const FILES = [
        'auto.js' => 'text/javascript; charset=utf-8',
        'client.js' => 'text/javascript; charset=utf-8',
        'details.js' => 'text/javascript; charset=utf-8',
        'profile.js' => 'text/javascript; charset=utf-8',
        'dialogs.js' => 'text/javascript; charset=utf-8',
        'dom.js' => 'text/javascript; charset=utf-8',
        'widget.js' => 'text/javascript; charset=utf-8',
        'voice.js' => 'text/javascript; charset=utf-8',
        'inner-threads.css' => 'text/css; charset=utf-8',
        'inner-threads-mark.png' => 'image/png',
        'LICENSE-Lucide.txt' => 'text/plain; charset=utf-8',
        'poppins-latin-400.woff2' => 'font/woff2',
        'poppins-latin-600.woff2' => 'font/woff2',
        'poppins-latin-700.woff2' => 'font/woff2',
    ];

    public static function baseUrl(): string
    {
        $url = route('inner-threads.assets', ['revision' => self::revision(), 'file' => 'auto.js'], false);

        return substr($url, 0, -strlen('/auto.js'));
    }

    public function __invoke(string $revision, string $file): BinaryFileResponse
    {
        abort_unless(isset(self::FILES[$file]) && $revision === self::revision(), 404);

        return response()->file(self::path($file), [
            'Content-Type' => self::FILES[$file],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function revision(): string
    {
        $hash = hash_init('sha256');
        foreach (array_keys(self::FILES) as $file) {
            hash_update_file($hash, self::path($file));
        }

        return substr(hash_final($hash), 0, 16);
    }

    private static function path(string $file): string
    {
        return __DIR__.'/../../resources/assets/'.$file;
    }
}
