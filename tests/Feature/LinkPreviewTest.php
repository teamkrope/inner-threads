<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use TeamKrope\InnerThreads\Support\PublicWeb;
use TeamKrope\InnerThreads\Tests\TestCase;

final class LinkPreviewTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII=';

    public function test_mixed_upload_keeps_the_website_card_and_private_thumbnail(): void
    {
        if (! class_exists(\DOMDocument::class)) {
            $this->markTestSkipped('Website metadata requires ext-dom.');
        }
        Storage::fake('local');
        $url = 'https://example.com/journal/';
        $image = base64_decode(self::PNG, true);
        $web = new class($url, $image) extends PublicWeb
        {
            public array $requests = [];

            public function __construct(private string $page, private string $image) {}

            public function get(string $url, string $accept, int $limit, float $deadline, bool $partial = false): ?array
            {
                $this->requests[] = $url;
                if ($url === $this->page) {
                    return ['url' => $url, 'type' => 'text/html', 'body' => '<head><title>Fallback</title>'
                        .'<meta property="og:title" content="Studio &amp; gallery"><meta name="description" content="The exhibition opens tomorrow.">'
                        .'<meta property="og:image" content="../poster.png"></head>'];
                }

                return ['url' => $url, 'type' => 'image/png', 'body' => $this->image];
            }
        };
        $this->app->instance(PublicWeb::class, $web);
        $owner = $this->user('Amina');
        $recipient = $this->user('Bilal');
        $other = $this->user('Cami');
        $path = self::API.'/conversations/'.$this->direct($owner, $recipient);
        $draft = $this->postJson($path.'/link-preview', ['url' => $url])->assertOk()
            ->assertJsonPath('preview.title', 'Studio & gallery')
            ->assertJsonPath('preview.description', 'The exhibition opens tomorrow.');
        $this->postJson($path.'/link-preview', ['url' => $url])->assertOk();
        self::assertSame([$url, 'https://example.com/poster.png'], $web->requests);
        $draftImage = $draft->json('preview.image_url');
        $this->get($draftImage)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($image);
        $this->actingAs($recipient)->get($draftImage)->assertNotFound();
        $this->actingAs($other)->postJson($path.'/link-preview', ['url' => $url])->assertNotFound();

        $text = "Here is the full update.\n({$url})";
        $sent = $this->actingAs($owner)->post($path.'/messages', [
            'text' => $text,
            'link_preview_url' => $url,
            'attachments' => [
                UploadedFile::fake()->createWithContent('photo.png', $image),
                UploadedFile::fake()->create('clip.mp4', 2, 'video/mp4'),
                UploadedFile::fake()->createWithContent('notes.txt', 'Studio checklist'),
            ],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(3, 'message.attachments')
            ->assertJsonPath('message.text', $text)->assertJsonPath('message.link_preview.url', $url);
        $id = $sent->json('message.id');
        $previewImage = $sent->json('message.link_preview.image_url');
        $this->assertDatabaseHas('tkit_link_previews', ['message_id' => $id, 'encrypted' => true]);
        $this->actingAs($other)->get($previewImage)->assertNotFound();
        $this->actingAs($recipient)->get($previewImage)->assertOk()->assertContent($image);
        $this->getJson($path.'/messages/'.$id)->assertOk()->assertJsonPath('message.link_preview.title', 'Studio & gallery');
        $this->actingAs($owner)->patchJson($path.'/messages/'.$id, ['text' => "Revised details\n{$url}"])->assertOk()
            ->assertJsonPath('message.link_preview.url', $url);
        $this->patchJson($path.'/messages/'.$id, ['text' => $text, 'link_preview_url' => null])->assertOk()
            ->assertJsonPath('message.link_preview', null);
        $this->get($previewImage)->assertNotFound();
        $this->postJson($path.'/messages', ['text' => $text])->assertCreated()
            ->assertJsonPath('message.link_preview', null);
        $this->postJson($path.'/messages', ['text' => 'No link attached', 'link_preview_url' => $url])->assertCreated()
            ->assertJsonPath('message.link_preview', null);
    }

    public function test_unavailable_and_disabled_previews_leave_urls_sendable(): void
    {
        $path = self::API.'/conversations/'.$this->direct($this->user('Amina'), $this->user('Bilal'));
        $url = 'http://localhost/';
        $this->postJson($path.'/link-preview', ['url' => $url])->assertOk()->assertJsonPath('preview', null);
        $this->postJson($path.'/messages', ['text' => $url, 'link_preview_url' => $url])->assertCreated()
            ->assertJsonPath('message.text', $url)->assertJsonPath('message.link_preview', null);
        config(['inner-threads.features.link_previews' => false]);
        $this->postJson($path.'/link-preview', ['url' => $url])->assertNotFound();
        $this->postJson($path.'/messages', ['text' => $url])->assertCreated()->assertJsonPath('message.text', $url);
    }
}
