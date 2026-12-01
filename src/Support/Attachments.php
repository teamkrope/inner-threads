<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use TeamKrope\InnerThreads\Models\Attachment;

final class Attachments
{
    public function store(Context $context, int $conversation, UploadedFile $file): array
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

    public static function canPreview(Attachment $attachment): bool
    {
        return MessageRules::enabled('attachments')
            && config('inner-threads.attachments.image_preview')
            && in_array($attachment->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    public function response(Attachment $attachment, bool $preview): StreamedResponse
    {
        abort_if($preview && ! self::canPreview($attachment), 404);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);

        $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($attachment->name)) ?: 'attachment';
        $disposition = HeaderUtils::makeDisposition($preview ? 'inline' : 'attachment', $attachment->name, $fallback);

        return response()->stream(
            function () use ($disk, $attachment): void {
                $stream = $disk->readStream($attachment->path);
                if (! is_resource($stream)) {
                    throw new RuntimeException('The Inner Threads attachment could not be read.');
                }
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            200,
            [
                'Content-Type' => $preview ? $attachment->mime_type : 'application/octet-stream',
                'Content-Length' => (string) $attachment->bytes,
                'Content-Disposition' => $disposition,
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
        );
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
