<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Http\UploadedFile;
use TeamKrope\InnerThreads\Tests\TestCase;

final class ProfileTest extends TestCase
{
    public function test_global_mute_and_theme_are_scoped_to_the_viewer_and_keep_unread_counts(): void
    {
        $owner = $this->user('Amina');
        $peer = $this->user('Bilal');
        $chat = $this->direct($owner, $peer);
        $profile = self::API.'/profile';
        $bootstrap = self::API.'/bootstrap';
        $inbox = self::API.'/conversations?notifications=1&notifications_after=0';

        $this->patchJson($profile, ['theme' => 'dark', 'notifications_muted' => true])->assertOk()
            ->assertJsonPath('profile.theme', 'dark')->assertJsonPath('profile.notifications_muted', true);
        $this->patchJson($profile, ['theme' => 'sepia'])->assertUnprocessable();
        $this->getJson($bootstrap)->assertOk()->assertJsonPath('profile.theme', 'dark');
        $this->actingAs($peer)->getJson($bootstrap)->assertOk()
            ->assertJsonPath('profile.theme', null)->assertJsonPath('profile.notifications_muted', false);
        $this->send($chat, 'Arrived during global mute');
        $this->actingAs($owner)->getJson($inbox)->assertOk()
            ->assertJsonPath('unread_total', 1)->assertJsonMissingPath('notifications');
        $this->patchJson($profile, ['notifications_muted' => false])->assertOk()
            ->assertJsonPath('profile.theme', 'dark');
        $this->getJson($inbox)->assertOk()->assertJsonPath('unread_total', 1)->assertJsonPath('notifications', []);

        $new = $this->actingAs($peer)->send($chat, 'Arrived after global mute');
        $this->actingAs($owner)->getJson($inbox)->assertOk()
            ->assertJsonPath('unread_total', 2)
            ->assertJsonPath('notifications', [['conversation_id' => $chat, 'message_id' => $new]]);

        config(['inner-threads.users.workspace' => 'other workspace']);
        $this->getJson($bootstrap)->assertOk()->assertJsonPath('profile.theme', null);
    }

    public function test_a_photo_is_private_to_the_workspace_and_can_be_removed(): void
    {
        $owner = $this->user('Amina');
        $peer = $this->user('Bilal');
        $chat = $this->direct($owner, $peer);
        $route = self::API.'/profile/photo';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII=');
        $this->post($route, ['photo' => UploadedFile::fake()->createWithContent('not-a-photo.png', 'invalid')],
            ['Accept' => 'application/json'])->assertUnprocessable();

        $result = $this->post($route, ['photo' => UploadedFile::fake()->createWithContent('avatar.png', $png)],
            ['Accept' => 'application/json'])->assertOk()->assertJsonPath('profile.has_photo', true);
        $url = $result->json('user.avatar_url');
        $this->actingAs($peer)->getJson(self::API.'/conversations/'.$chat)->assertOk()
            ->assertJsonPath('conversation.avatar_url', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($png);
        config(['inner-threads.users.workspace' => 'other workspace']);
        $this->get($url)->assertNotFound();
        config(['inner-threads.users.workspace' => 'default']);

        $this->actingAs($owner)->deleteJson($route)->assertOk()
            ->assertJsonPath('profile.has_photo', false)->assertJsonPath('user.avatar_url', null);
        $this->get($url)->assertNotFound();
    }
}
