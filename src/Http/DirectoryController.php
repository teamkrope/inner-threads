<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use TeamKrope\InnerThreads\Contracts\UserDirectory;
use TeamKrope\InnerThreads\Events\ConversationChanged;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Support\BodyCipher;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ConversationAccess;
use TeamKrope\InnerThreads\Support\MessageRules;
use TeamKrope\InnerThreads\Support\Realtime;

final class DirectoryController
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly ConversationAccess $access,
        private readonly BodyCipher $cipher,
    ) {}

    public function bootstrap(Request $request): JsonResponse
    {
        $context = Context::fromRequest($request);
        $profile = $this->directory->profiles($context, [$context->id])[$context->id] ?? [
            'id' => $context->id,
            'name' => (string) ($context->viewer->name ?? __('inner-threads::widget.you')),
            'avatar_url' => null,
        ];
        $poll = max(3000, (int) config('inner-threads.realtime.poll_interval_ms'));

        return response()->json([
            'user' => $profile,
            'features' => config('inner-threads.features'),
            'limits' => [
                'text' => max(1, min(100000, (int) config('inner-threads.messages.max_length'))),
                'files' => max(1, min(10, (int) config('inner-threads.attachments.max_files'))),
                'file_bytes' => max(1, (int) config('inner-threads.attachments.max_kilobytes')) * 1024,
                'groups' => max(2, min(200, (int) config('inner-threads.groups.max_members'))),
                'mime_types' => config('inner-threads.attachments.allowed_mime_types'),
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
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $context = Context::fromRequest($request);
        $limit = max(1, min(50, (int) config('inner-threads.search.results_limit')));

        return response()->json(['people' => $this->directory->search($context, (string) ($data['q'] ?? ''), $limit)]);
    }

    public function search(Request $request): JsonResponse
    {
        MessageRules::requireFeature('search');
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $context = Context::fromRequest($request);
        $limit = max(1, min(50, (int) config('inner-threads.search.results_limit')));
        $scan = max(1, min(2000, (int) config('inner-threads.search.message_scan_limit')));
        $needle = mb_strtolower($data['q']);
        $chats = $this->access->inbox($context);
        $messages = Message::query()->whereIn('conversation_id', (clone $chats)->select('id'))
            ->whereNull('deleted_at')->whereNotNull('body')->notHiddenFor($context->actor)
            ->whereExists(fn (Builder $query) => $query->from('inner_threads_memberships')
                ->whereColumn('conversation_id', 'inner_threads_messages.conversation_id')
                ->whereColumn('inner_threads_messages.id', '>', 'visible_after')->where('actor', $context->actor))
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
            'people' => $this->directory->search($context, $data['q'], $limit),
            'groups' => $chats->where('type', 'group')->orderByDesc('last_message_id')
                ->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", ['%'.strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']).'%'])
                ->limit($limit)->get(['id', 'title']),
            'messages' => $results,
            'message_scan_truncated' => $messages->count() > $scan,
        ]);
    }
}
