<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use TeamKrope\InnerThreads\Events\ConversationChanged;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Support\Attachments;
use TeamKrope\InnerThreads\Support\BodyCipher;
use TeamKrope\InnerThreads\Support\ContactVisibility;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ConversationAccess;
use TeamKrope\InnerThreads\Support\ConversationCommands;
use TeamKrope\InnerThreads\Support\MessageRules;
use TeamKrope\InnerThreads\Support\PublicWeb;
use TeamKrope\InnerThreads\Support\ProfilePreferences;
use TeamKrope\InnerThreads\Support\Realtime;

final class DirectoryController
{
    public function __construct(
        private readonly ContactVisibility $contacts,
        private readonly ConversationAccess $access,
        private readonly BodyCipher $cipher,
        private readonly ProfilePreferences $preferences,
    ) {}

    public function bootstrap(Request $request): JsonResponse
    {
        $context = Context::fromRequest($request);
        $poll = max(3000, (int) config('inner-threads.realtime.poll_interval_ms'));

        return response()->json([
            ...$this->preferences->current($context),
            'features' => config('inner-threads.features'),
            'limits' => [
                'delete_selection' => MessageRules::MAX_DELETE_BATCH,
                'text' => max(1, min(100000, (int) config('inner-threads.messages.max_length'))),
                'files' => Attachments::maxFiles(),
                'file_bytes' => Attachments::maxKilobytes() * 1024,
                'groups' => max(2, min(200, (int) config('inner-threads.groups.max_members'))),
                'profile_photo_bytes' => ProfilePreferences::MAX_PHOTO_KILOBYTES * 1024,
                'group_name' => ConversationCommands::MAX_GROUP_TITLE_LENGTH,
                'link_url' => PublicWeb::URL_LIMIT,
                'mime_types' => config('inner-threads.attachments.allowed_mime_types') ?? [],
                'voice_seconds' => max(1, min(600, (int) config('inner-threads.voice.max_seconds'))),
            ],
            'groups' => ['allow_member_leave' => (bool) config('inner-threads.groups.allow_member_leave')],
            'reactions' => config('inner-threads.messages.reactions'),
            'realtime' => [
                'channel' => config('inner-threads.realtime.enabled') ? Realtime::channel($context->workspace, $context->actor) : null,
                'event' => ConversationChanged::NAME,
                'poll_interval_ms' => $poll,
                'heartbeat_interval_ms' => max($poll, (int) config('inner-threads.realtime.heartbeat_interval_ms')),
            ],
        ]);
    }

    public function people(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'include_groups' => ['sometimes', 'boolean'],
            'inbox_page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $context = Context::fromRequest($request);
        $limit = max(1, min(50, (int) config('inner-threads.search.results_limit')));
        $query = (string) ($data['q'] ?? '');
        if (isset($data['inbox_page'])) {
            return response()->json($this->inboxPeople($context, (int) $data['inbox_page'], $limit));
        }
        $people = $this->contacts->search($context, $query, $limit);
        $result = ['people' => $this->preferences->withPhotos($context, $people)];
        if (! empty($data['include_groups'])) {
            $result['groups'] = MessageRules::enabled('groups')
                ? $this->findGroups($context, $query, $limit) : [];
        }

        return response()->json($result);
    }

    private function inboxPeople(Context $context, int $page, int $limit): array
    {
        [$people, $next] = $this->contacts->inboxPage($context, $page, $limit);
        if ($people === []) {
            return ['people' => [], 'next_inbox_page' => $next];
        }
        $actors = array_map(fn (array $person): string => Context::encode((string) $person['id']), $people);
        $existing = Membership::query()
            ->join('tkit_conversations as direct', 'direct.id', '=', 'tkit_memberships.conversation_id')
            ->join('tkit_memberships as own', fn ($join) => $join->on('own.conversation_id', '=', 'direct.id')
                ->where('own.actor', $context->actor))
            ->whereIn('tkit_memberships.actor', $actors)
            ->whereIn('direct.id', $this->access->inbox($context, null)->where('type', 'direct')->select('id'))
            ->get(['tkit_memberships.actor', 'direct.id as conversation_id', 'direct.last_message_id', 'own.archived'])
            ->keyBy('actor');

        $contacts = [];
        foreach ($people as $person) {
            $id = (string) $person['id'];
            $chat = $existing->get(Context::encode($id));
            if ($id === $context->id || $chat?->archived || $chat?->last_message_id) {
                continue;
            }
            $contacts[] = $chat ? [...$person, 'conversation_id' => (int) $chat->conversation_id] : $person;
        }

        return ['people' => $this->preferences->withPhotos($context, $contacts), 'next_inbox_page' => $next];
    }

    public function search(Request $request): JsonResponse
    {
        MessageRules::requireFeature('search');
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $context = Context::fromRequest($request);
        $limit = max(1, min(50, (int) config('inner-threads.search.results_limit')));
        $scan = max(1, min(2000, (int) config('inner-threads.search.message_scan_limit')));
        $people = $this->preferences->withPhotos($context, $this->contacts->search($context, $data['q'], $limit));
        if (! MessageRules::enabled('message_search')) {
            return response()->json(['people' => $people, 'groups' => [], 'messages' => [], 'message_scan_truncated' => false]);
        }

        $needle = mb_strtolower($data['q']);
        $chats = $this->access->inbox($context, null);
        $messages = Message::query()->whereIn('conversation_id', (clone $chats)->select('id'))
            ->whereNull('deleted_at')->whereNotNull('body')->notHiddenFor($context->actor)
            ->whereExists(fn (Builder $query) => $query->from('tkit_memberships')
                ->whereColumn('conversation_id', 'tkit_messages.conversation_id')
                ->whereColumn('tkit_messages.id', '>', 'visible_after')->where('actor', $context->actor))
            ->orderByDesc('id')->limit($scan + 1)->get();
        $results = [];
        foreach ($messages->take($scan) as $message) {
            $body = $this->cipher->read($message);
            $position = mb_stripos($body, $needle);
            if ($position === false) {
                continue;
            }

            $start = max(0, $position - 35);
            $results[] = [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'sender_id' => Context::decode($message->sender),
                'text' => ($start ? '…' : '').mb_substr($body, $start, 140),
                'created_at' => $message->created_at->toISOString(),
            ];
            if (count($results) === $limit) {
                break;
            }
        }

        return response()->json([
            'people' => $people,
            'groups' => $this->findGroups($context, $data['q'], $limit),
            'messages' => $results,
            'message_scan_truncated' => $messages->count() > $scan,
        ]);
    }

    private function findGroups(Context $context, string $query, int $limit): Collection
    {
        $needle = strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']);

        return $this->access->inbox($context, $query === '' ? false : null)
            ->where('type', 'group')
            ->when($query !== '', fn ($groups) => $groups->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", ['%'.$needle.'%']))
            ->with('photo:conversation_id,key')
            ->orderByDesc('last_message_id')->orderByDesc('id')->limit($limit)->get(['id', 'title'])
            ->map(fn (Conversation $group): array => [
                'id' => $group->id,
                'title' => $group->title,
                ...(MessageRules::enabled('groups') && $group->photo ? ['avatar_url' => $group->photo->url()] : []),
            ]);
    }
}
