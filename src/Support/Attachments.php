<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use TeamKrope\InnerThreads\Models\Attachment;

final class Attachments
{
    private const VOICE_TYPES = [
        'audio/webm' => 'audio/webm',
        'video/webm' => 'audio/webm',
        'audio/mp4' => 'audio/mp4',
        'audio/x-m4a' => 'audio/mp4',
        'video/mp4' => 'audio/mp4',
        'audio/ogg' => 'audio/ogg',
        'application/ogg' => 'audio/ogg',
    ];

    public static function maxFiles(): int
    {
        return max(1, (int) config('inner-threads.attachments.max_files'));
    }

    public static function maxKilobytes(): int
    {
        return max(1, (int) config('inner-threads.attachments.max_kilobytes'));
    }

    public function store(Context $context, int $conversation, UploadedFile $file, bool $voice = false): array
    {
        $disk = config('inner-threads.attachments.disk');
        if ($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public') {
            throw new RuntimeException('Inner Threads attachments require a private filesystem disk.');
        }

        $root = trim(config('inner-threads.attachments.directory'), '/');
        $directory = "{$root}/{$context->workspace}/{$conversation}";
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', $file->getClientOriginalName()) ?: 'attachment';
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $bytes = (int) $file->getSize();
        if ($voice) {
            $mime = self::VOICE_TYPES[$mime] ?? null;
            if ($mime === null || $bytes === 0) {
                throw ValidationException::withMessages(['voice_message' => __('inner-threads::widget.voice_invalid')]);
            }
        }
        $path = Storage::disk($disk)->putFileAs($directory, $file, (string) Str::uuid());
        if ($path === false) {
            throw new RuntimeException('The Inner Threads attachment could not be stored.');
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'name' => mb_substr($name, 0, 180),
            'mime_type' => $mime,
            'bytes' => $bytes,
        ];
    }

    public static function previewType(Attachment $attachment): ?string
    {
        if (! MessageRules::enabled('attachments')) {
            return null;
        }
        $type = self::mediaType($attachment->mime_type);

        return $type !== null && config("inner-threads.attachments.{$type}_preview") ? $type : null;
    }

    public static function mediaType(string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg', 'image/png', 'image/gif', 'image/webp' => 'image',
            'video/mp4', 'video/webm' => 'video',
            default => null,
        };
    }

    public static function canPlay(Attachment $attachment): bool
    {
        return in_array($attachment->mime_type, self::VOICE_TYPES, true);
    }

    public function response(Request $request, Attachment $attachment, bool $preview, bool $voice = false): StreamedResponse
    {
        $previewType = $voice ? null : self::previewType($attachment);
        abort_if($preview && ! ($voice ? self::canPlay($attachment) : $previewType !== null), 404);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);

        $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($attachment->name)) ?: 'attachment';
        $disposition = HeaderUtils::makeDisposition($preview ? 'inline' : 'attachment', $attachment->name, $fallback);

        $headers = [
            'Content-Type' => $preview ? $attachment->mime_type : 'application/octet-stream',
            'Content-Length' => (string) $attachment->bytes,
            'Content-Disposition' => $disposition,
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        $offset = 0;
        $length = $attachment->bytes;
        $status = 200;
        if ($preview && ($voice || $previewType === 'video')) {
            $headers['Accept-Ranges'] = 'bytes';
            $range = $request->headers->get('Range', '');
            if ($request->isMethod('GET') && ! $request->headers->has('If-Range')
                && preg_match('/^bytes=(\d*)-(\d*)$/iD', $range, $parts) && ($parts[1] !== '' || $parts[2] !== '')) {
                $offset = $parts[1] === '' ? max(0, $length - (int) $parts[2]) : (int) $parts[1];
                $end = $parts[1] === '' || $parts[2] === '' ? $length - 1 : min($length - 1, (int) $parts[2]);
                if ($offset > $end) {
                    return response()->stream(static fn () => null, 416, [
                        ...$headers, 'Content-Range' => 'bytes */'.$length, 'Content-Length' => '0',
                    ]);
                }
                $headers['Content-Range'] = "bytes {$offset}-{$end}/{$length}";
                $length = $end - $offset + 1;
                $headers['Content-Length'] = (string) $length;
                $status = 206;
            }
        }

        return response()->stream(
            function () use ($request, $disk, $attachment, $offset, $length, $status): void {
                if ($request->isMethod('HEAD')) {
                    return;
                }
                $stream = $disk->readStream($attachment->path);
                if (! is_resource($stream)) {
                    throw new RuntimeException('The Inner Threads attachment could not be read.');
                }
                try {
                    if ($status === 206) {
                        $this->streamRange($stream, $offset, $length);
                    } else {
                        fpassthru($stream);
                    }
                } finally {
                    fclose($stream);
                }
            },
            $status,
            $headers,
        );
    }

    private function streamRange($stream, int $offset, int $length): void
    {
        if ($offset > 0 && (! stream_get_meta_data($stream)['seekable'] || @fseek($stream, $offset) !== 0)) {
            // Remote filesystem streams can only be read forward.
            while ($offset > 0) {
                $skipped = fread($stream, min($offset, 8192));
                if ($skipped === false || $skipped === '') {
                    return;
                }
                $offset -= strlen($skipped);
            }
        }

        $output = fopen('php://output', 'wb');
        try {
            stream_copy_to_stream($stream, $output, $length);
        } finally {
            fclose($output);
        }
    }

    /** @param iterable<array{disk: string, path: string}> $files */
    public function remove(iterable $files): void
    {
        foreach ($files as $file) {
            try {
                if (! Storage::disk($file['disk'])->delete($file['path'])) {
                    throw new RuntimeException('Could not remove an Inner Threads attachment from storage.');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
