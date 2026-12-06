<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use TeamKrope\InnerThreads\Contracts\UserDirectory;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\EloquentDirectory;
use TeamKrope\InnerThreads\Tests\TestCase;

final class DirectoryInboxTest extends TestCase
{
    public function test_inbox_directory_pages_keep_empty_direct_chats_and_exclude_archived_or_messaged_chats(): void
    {
        config(['inner-threads.search.results_limit' => 2]);
        $viewer = $this->user('Viewer');
        $active = $this->user('A active');
        $archived = $this->user('B archived');
        $this->user('C unavailable', ['active' => false]);
        $contact = $this->user('D contact');
        $other = $this->user('E contact');
        $last = $this->user('F contact');
        $activeId = $this->direct($viewer, $active);
        $this->send($activeId, 'A message for the inbox');
        $archivedId = $this->direct($viewer, $archived);
        $emptyId = $this->direct($viewer, $contact);
        $this->putJson(self::API."/conversations/{$archivedId}/archive", ['archived' => true])->assertNoContent();

        $this->getJson(self::API.'/people?inbox_page=1')->assertOk()
            ->assertExactJson(['people' => [], 'next_inbox_page' => 2]);
        $this->getJson(self::API.'/people?inbox_page=2')->assertOk()
            ->assertJsonCount(2, 'people')->assertJsonPath('people.0.id', (string) $contact->id)
            ->assertJsonPath('people.0.conversation_id', $emptyId)
            ->assertJsonPath('people.1.id', (string) $other->id)->assertJsonPath('next_inbox_page', 3);
        $this->getJson(self::API.'/people?inbox_page=3')->assertOk()
            ->assertJsonCount(1, 'people')->assertJsonPath('people.0.id', (string) $last->id)
            ->assertJsonPath('next_inbox_page', null);
        $this->getJson(self::API.'/conversations')->assertOk()
            ->assertJsonPath('conversations.0.id', $activeId)
            ->assertJsonPath('conversations.0.peer_id', (string) $active->id);
    }

    public function test_custom_directory_keeps_its_existing_search_restrictions(): void
    {
        app()->instance(UserDirectory::class, new class extends EloquentDirectory
        {
            public function search(Context $context, string $query, int $limit): array
            {
                return [];
            }
        });
        $this->user('Restricted contact');
        $this->actingAs($this->user('Viewer'))->getJson(self::API.'/people?inbox_page=1')->assertOk()
            ->assertExactJson(['people' => [], 'next_inbox_page' => null]);
    }
}
