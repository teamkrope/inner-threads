<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use TeamKrope\InnerThreads\Tests\TestCase;

final class VoiceMessageTest extends TestCase
{
    // A short silent Ogg/Opus recording.
    private const SAMPLE = 'T2dnUwACAAAAAAAAAAAiCeBmAAAAAKd21cQBE09wdXNIZWFkAQE4AYC7AAAAAABPZ2dTAAAAAAAAAAAAACIJ4GYBAAAAq0VbwwE9T3B1c1RhZ3MMAAAATGF2ZjYyLjMuMTAwAQAAAB0AAABlbmNvZGVyPUxhdmM2Mi4xMS4xMDAgbGlib3B1c09nZ1MABGgNAAAAAAAAIgngZgIAAAD0U5djBAMDAwP4//74//74//74//4=';

    public function test_voice_message_can_be_replayed_and_downloaded_only_by_members(): void
    {
        Storage::fake('local');
        $sender = $this->user('Sender');
        $recipient = $this->user('Recipient');
        $other = $this->user('Other');
        $chat = $this->direct($sender, $recipient);
        $messages = self::API."/conversations/{$chat}/messages";
        $audio = base64_decode(self::SAMPLE, true);
        $clientId = (string) Str::uuid();

        config(['inner-threads.features.attachments' => false, 'inner-threads.attachments.allowed_mime_types' => ['image/png']]);
        $this->getJson(self::API.'/bootstrap')->assertOk()->assertJsonPath('features.voice_messages', true)
            ->assertJsonPath('limits.voice_seconds', 120);
        $send = fn () => $this->post($messages, [
            'voice_message' => UploadedFile::fake()->createWithContent('voice.ogg', $audio), 'client_id' => $clientId,
            'voice_duration_ms' => '65', 'voice_waveform' => ['0', '20', '100'],
        ], ['Accept' => 'application/json']);
        $sent = $send()->assertCreated()->assertJsonPath('message.text', null)
            ->assertJsonPath('message.attachments.0.mime_type', 'audio/ogg')->assertJsonPath('message.attachments.0.preview_url', null)
            ->assertJsonPath('message.attachments.0.audio_duration_ms', 65)
            ->assertJsonPath('message.attachments.0.audio_waveform', [0, 20, 100]);
        $id = $sent->json('message.id');
        $send()->assertOk()->assertJsonPath('message.id', $id);
        $playback = $sent->json('message.attachments.0.audio_url');
        $download = $sent->json('message.attachments.0.download_url');

        $this->actingAs($other)->get($playback)->assertNotFound();
        $this->actingAs($recipient)->getJson($messages)->assertOk()->assertJsonPath('messages.0.attachments.0.audio_url', $playback);
        $this->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('conversations.0.latest.text', 'Voice message')
            ->assertJsonPath('conversations.0.latest.is_voice', true)
            ->assertJsonPath('conversations.0.latest.voice_duration_ms', 65);
        $this->get($playback)->assertOk()->assertHeader('Content-Type', 'audio/ogg')->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($audio);
        $this->get($playback, ['Range' => 'bytes=2-9'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 2-9/'.strlen($audio))->assertStreamedContent(substr($audio, 2, 8));
        $this->get($playback, ['Range' => 'bytes=-4'])->assertStatus(206)->assertStreamedContent(substr($audio, -4));
        $this->get($playback, ['Range' => 'bytes=9999-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */'.strlen($audio));
        $this->get($download)->assertOk()->assertDownload('voice.ogg')->assertStreamedContent($audio);
        $this->putJson($messages.'/'.$id.'/star', ['starred' => true])->assertOk();
        $this->getJson(self::API.'/starred-messages')->assertOk()
            ->assertJsonPath('messages.0.message.attachments.0.audio_url', $playback)
            ->assertJsonPath('messages.0.message.attachments.0.audio_waveform', [0, 20, 100])
            ->assertJsonPath('messages.0.message.is_mine', false);

        config(['inner-threads.features.voice_messages' => false]);
        $this->get($playback)->assertOk();
        $send()->assertNotFound();
        $this->actingAs($sender)->deleteJson($messages.'/'.$id, ['scope' => 'everyone'])->assertNoContent();
        $this->assertDatabaseHas('tkit_messages', ['id' => $id, 'voice_metadata' => null]);
        $this->get($playback)->assertNotFound();
        $this->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('conversations.0.latest.text', 'This message was deleted.')
            ->assertJsonPath('conversations.0.latest.is_voice', false);
        $this->send($chat, 'Voice message');
        $this->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('conversations.0.latest.text', 'Voice message')
            ->assertJsonPath('conversations.0.latest.is_voice', false);
    }

    public function test_voice_upload_requires_supported_audio_and_cannot_be_mixed_with_other_content(): void
    {
        Storage::fake('local');
        $chat = $this->direct($this->user('Sender'), $this->user('Recipient'));
        $path = self::API."/conversations/{$chat}/messages";
        $invalid = tempnam(sys_get_temp_dir(), 'inner-threads-voice-');
        try {
            file_put_contents($invalid, '<html>Not a recording</html>');
            $this->post($path, [
                'voice_message' => new UploadedFile($invalid, 'voice.ogg', 'audio/ogg', UPLOAD_ERR_OK, true),
            ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('voice_message');
        } finally {
            unlink($invalid);
        }
        $this->post($path, [
            'voice_message' => UploadedFile::fake()->createWithContent('voice.ogg', base64_decode(self::SAMPLE, true)),
            'text' => 'Another payload',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('voice_message');
        $this->post($path, [
            'voice_message' => UploadedFile::fake()->createWithContent('voice.ogg', base64_decode(self::SAMPLE, true)),
            'voice_duration_ms' => 600001, 'voice_waveform' => [101],
        ], ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonValidationErrors(['voice_duration_ms', 'voice_waveform.0']);
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'messages');
        $this->send($chat, 'Text messages still work');
        $this->post($path, [
            'voice_message' => UploadedFile::fake()->createWithContent('voice.ogg', base64_decode(self::SAMPLE, true)),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('message.attachments.0.audio_duration_ms', null)
            ->assertJsonPath('message.attachments.0.audio_waveform', []);
        $this->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('conversations.0.latest.is_voice', true)
            ->assertJsonPath('conversations.0.latest.voice_duration_ms', null);
    }
}
