<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use TeamKrope\InnerThreads\Models\Attachment;
use TeamKrope\InnerThreads\Tests\TestCase;

final class AttachmentTest extends TestCase
{
    public function test_upload_limits_default_to_fifty_attachments_and_two_gib_per_file(): void
    {
        Storage::fake('local');
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $path = self::API."/conversations/{$chat}/messages";
        $twoGib = 2 * 1024 * 1024;
        $this->getJson(self::API.'/bootstrap')->assertOk()
            ->assertJsonPath('limits.files', 50)->assertJsonPath('limits.file_bytes', $twoGib * 1024);

        $files = array_map(fn (int $index) => UploadedFile::fake()->create("file-{$index}.bin", 1), range(1, 50));
        $this->post($path, [
            'attachment_count' => 50,
            'attachments' => $files,
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(50, 'message.attachments');
        $files[] = UploadedFile::fake()->create('file-51.bin', 1);
        $this->post($path, ['attachments' => $files], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('attachments');

        $this->post($path, ['attachments' => [UploadedFile::fake()->create('boundary.bin', $twoGib)]], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('message.attachments.0.bytes', $twoGib * 1024);
        $this->post($path, ['attachments' => [UploadedFile::fake()->create('over.bin', $twoGib + 1)]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
    }

    public function test_attachment_limits_can_be_overridden_and_incomplete_batches_are_rejected(): void
    {
        Storage::fake('local');
        config(['inner-threads.attachments.max_files' => 51, 'inner-threads.attachments.max_kilobytes' => 4]);
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $path = self::API."/conversations/{$chat}/messages";
        $this->getJson(self::API.'/bootstrap')->assertOk()
            ->assertJsonPath('limits.files', 51)->assertJsonPath('limits.file_bytes', 4096);

        $files = array_map(fn (int $index) => UploadedFile::fake()->create("file-{$index}.bin", 4), range(1, 51));
        $this->post($path, [
            'text' => 'Keep the caption with its complete attachment batch.',
            'attachment_count' => 51, 'attachments' => array_slice($files, 0, 20),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachments');
        $this->assertDatabaseCount('tkit_messages', 0);
        $this->assertDatabaseCount('tkit_attachments', 0);

        $this->post($path, ['attachments' => [UploadedFile::fake()->create('over.bin', 5)]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
        $this->post($path, ['attachment_count' => 51, 'attachments' => $files], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonCount(51, 'message.attachments');
    }

    public function test_mixed_batch_splits_media_and_documents_in_one_idempotent_send(): void
    {
        Storage::fake('local');
        $recipient = $this->user('Bilal');
        $chat = $this->direct($this->user('Amina'), $recipient);
        $path = self::API."/conversations/{$chat}/messages";
        $key = (string) Str::uuid();
        $data = fn () => [
            'client_id' => $key,
            'text' => 'Comparison photos and the signed quote',
            'split_attachments' => true,
            'attachment_count' => 7,
            'attachments' => [
                UploadedFile::fake()->createWithContent('quote.txt', 'Original quote'),
                ...array_map(fn (int $number) => UploadedFile::fake()->create("angle-{$number}.png", 1, 'image/png'), range(1, 6)),
            ],
        ];
        $first = $this->post($path, $data(), ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonCount(2, 'messages')->assertJsonCount(6, 'message.attachments')
            ->assertJsonPath('messages.0.text', 'Comparison photos and the signed quote')
            ->assertJsonPath('messages.1.text', null)
            ->assertJsonPath('messages.1.attachments.0.name', 'quote.txt');

        $this->post($path, $data(), ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('messages.0.id', $first->json('messages.0.id'))
            ->assertJsonPath('messages.1.id', $first->json('messages.1.id'));
        $this->assertDatabaseCount('tkit_messages', 2);
        $this->assertDatabaseCount('tkit_attachments', 7);
        $this->actingAs($recipient)->getJson($path)->assertOk()
            ->assertJsonPath('messages.1.id', $first->json('messages.1.id'));
        $this->get($first->json('messages.1.attachments.0.download_url'))->assertOk()
            ->assertStreamedContent('Original quote');
    }

    public function test_private_downloads_check_membership_and_delete_removes_the_file(): void
    {
        Storage::fake('local');
        $a = $this->user('Amina');
        $b = $this->user('Bilal');
        $other = $this->user('Cami');
        $chat = $this->direct($a, $b);
        $path = self::API."/conversations/{$chat}/messages";
        $file = UploadedFile::fake()->createWithContent('note.txt', "Example private contents\n");
        $send = $this->post($path, ['attachments' => [$file]], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('message.attachments.0.name', 'note.txt')
            ->assertJsonPath('message.attachments.0.preview_url', null);
        $id = $send->json('message.id');
        $attachment = Attachment::query()->firstOrFail();
        Storage::disk('local')->assertExists($attachment->path);
        $download = $send->json('message.attachments.0.download_url');

        $this->actingAs($other)->getJson($download)->assertNotFound();
        $this->actingAs($b)->get($download)->assertOk()->assertHeader('Content-Type', 'application/octet-stream')
            ->assertStreamedContent("Example private contents\n");
        $this->getJson($download.'/preview')->assertNotFound();
        $this->actingAs($a)->deleteJson("{$path}/{$id}", ['scope' => 'everyone'])->assertNoContent();
        $this->getJson($download)->assertNotFound();
        Storage::disk('local')->assertMissing($attachment->path);
    }

    public function test_default_accepts_documents_and_preserves_private_downloads(): void
    {
        Storage::fake('local');
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $word = UploadedFile::fake()->create('Invoice Template.docx', 70, $mime);
        $html = '<html><body>Example attachment</body></html>';
        $this->getJson(self::API.'/bootstrap')->assertOk()->assertJsonPath('limits.mime_types', []);
        $sent = $this->post(self::API."/conversations/{$chat}/messages", [
            'attachments' => [$word, UploadedFile::fake()->createWithContent('notes.html', $html)],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('message.attachments.0.name', 'Invoice Template.docx')
            ->assertJsonPath('message.attachments.0.mime_type', $mime)
            ->assertJsonPath('message.attachments.0.preview_url', null)
            ->assertJsonPath('message.attachments.1.preview_url', null);
        $this->get($sent->json('message.attachments.0.download_url'))->assertOk()->assertDownload('Invoice Template.docx');
        $this->get($sent->json('message.attachments.1.download_url'))->assertOk()->assertDownload('notes.html')
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent($html);
    }

    public function test_configured_mime_allowlist_and_image_preview(): void
    {
        Storage::fake('local');
        config(['inner-threads.attachments.allowed_mime_types' => ['image/png']]);
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $path = self::API."/conversations/{$chat}/messages";
        $html = UploadedFile::fake()->createWithContent('notes.html', '<html><body>Example attachment</body></html>');
        $this->post($path, ['attachments' => [$html]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('attachments.0');

        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII=');
        $png = UploadedFile::fake()->createWithContent('small.png', $image);
        $sent = $this->post($path, ['attachments' => [$png]], ['Accept' => 'application/json'])->assertCreated();
        $preview = $sent->json('message.attachments.0.preview_url');
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($image);
    }

    public function test_video_upload_supports_private_playback_and_download(): void
    {
        Storage::fake('local');
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $video = UploadedFile::fake()->create('marina.mp4', 2, 'video/mp4');
        $sent = $this->post(self::API."/conversations/{$chat}/messages", ['attachments' => [$video]], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('message.attachments.0.mime_type', 'video/mp4')
            ->assertJsonPath('message.attachments.0.preview_type', 'video');
        $this->get($sent->json('message.attachments.0.preview_url'), ['Range' => 'bytes=0-63'])
            ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')->assertHeader('Accept-Ranges', 'bytes');
        $this->get($sent->json('message.attachments.0.download_url'))->assertOk()
            ->assertDownload('marina.mp4');
    }
}
