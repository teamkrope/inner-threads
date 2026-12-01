<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use TeamKrope\InnerThreads\Models\Attachment;
use TeamKrope\InnerThreads\Tests\TestCase;

final class AttachmentTest extends TestCase
{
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

    public function test_mime_allowlist_and_image_preview(): void
    {
        Storage::fake('local');
        $chat = $this->direct($this->user('Amina'), $this->user('Bilal'));
        $path = self::API."/conversations/{$chat}/messages";
        $html = UploadedFile::fake()->createWithContent('unsafe.html', '<html><script>example</script></html>');
        $this->post($path, ['attachments' => [$html]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('attachments.0');

        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII=');
        $png = UploadedFile::fake()->createWithContent('small.png', $image);
        $sent = $this->post($path, ['attachments' => [$png]], ['Accept' => 'application/json'])->assertCreated();
        $preview = $sent->json('message.attachments.0.preview_url');
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($image);
    }
}
