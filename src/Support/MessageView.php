<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use TeamKrope\InnerThreads\Models\Attachment;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Models\Reaction;
use TeamKrope\InnerThreads\Models\ReceiptEvent;

final class MessageView
{
    public function __construct(
        private readonly ProfilePreferences $preferences,
        private readonly BodyCipher $cipher,
        private readonly LinkPreviews $linkPreviews,
    ) {}

    public function render(Context $context, Conversation $conversation, Membership $membership, Collection $messages): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $messages->load(['attachments', 'reactions' => fn ($query) => $query->orderBy('id'), 'replyTo' => fn ($query) => $query
            ->where('conversation_id', $conversation->id)
            ->where('id', '>', $membership->visible_after)
            ->notHiddenFor($context->actor)]);
        $showPreviews = MessageRules::enabled('link_previews');
        if ($showPreviews) {
            $messages->load('linkPreview:message_id,body,encrypted,image_type');
        }
        $authors = $messages->flatMap(fn (Message $message): array => array_filter([
            $message->sender, $message->replyTo?->sender, ...($message->group_event['members'] ?? []),
        ]))
            ->uniqueStrict()->map([Context::class, 'decode'])->values()->all();
        $profiles = $this->preferences->profiles($context, $authors);
        $conversation->loadMissing('members');
        $starred = DB::table('tkit_starred_messages')->where('membership_id', $membership->id)
            ->whereIn('message_id', $messages->modelKeys())->pluck('message_id')->flip();

        return $messages->map(function (Message $message) use ($context, $profiles, $conversation, $starred, $showPreviews): array {
            $deleted = $message->deleted_at !== null;
            $activity = $message->group_event !== null;
            $sender = Context::decode($message->sender);
            $reply = $deleted ? null : $message->replyTo;
            $deleteUntil = MessageRules::deleteExpiresAt($message, $context->actor);

            return [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'client_id' => $message->sender === $context->actor ? $message->client_id : null,
                'sender_id' => $sender,
                'sender_name' => $profiles[$sender]['name'] ?? __('inner-threads::widget.unknown_user'),
                'sender_avatar_url' => $profiles[$sender]['avatar_url'] ?? null,
                'is_mine' => $message->sender === $context->actor,
                'starred' => ! $deleted && $starred->has($message->id),
                'text' => $deleted ? null : ($activity ? GroupActivity::text($context, $message, $profiles) : $this->cipher->read($message)),
                ...($activity ? ['group_event' => $message->group_event['type']] : []),
                'mention_all' => $deleted ? false : $message->mention_all,
                'link_preview' => ! $deleted && $showPreviews ? $this->linkPreviews->view($message) : null,
                'created_at' => $message->created_at->toISOString(),
                'edited_at' => $message->edited_at?->toISOString(),
                'deleted_at' => $message->deleted_at?->toISOString(),
                'mentions' => $deleted ? [] : array_map([Context::class, 'decode'], $message->mentions ?? []),
                'reply_to' => $reply ? [
                    'id' => $reply->id,
                    'sender_name' => $profiles[Context::decode($reply->sender)]['name'] ?? __('inner-threads::widget.unknown_user'),
                    'text' => $reply->deleted_at
                        ? __('inner-threads::widget.message_deleted')
                        : mb_substr($this->cipher->read($reply) ?? $reply->attachmentLabel(), 0, 140),
                ] : null,
                'attachments' => $deleted || (! $message->is_voice && ! MessageRules::enabled('attachments'))
                    ? []
                    : $message->attachments->map(fn (Attachment $attachment): array => $this->attachment(
                        $attachment, $message->is_voice, $message->voice_metadata,
                    ))->all(),
                'reactions' => $deleted || ! MessageRules::enabled('reactions') ? [] : $message->reactions
                    ->groupBy('emoji')->map(fn ($items, string $emoji): array => [
                        'emoji' => $emoji,
                        'count' => $items->count(),
                        'mine' => $items->contains(fn (Reaction $reaction): bool => $reaction->actor === $context->actor),
                    ])->values()->all(),
                'receipts' => $activity || $deleted || $message->sender !== $context->actor || ! MessageRules::enabled('receipts')
                    ? null
                    : $this->receipts($conversation, $message),
                'can_edit' => MessageRules::canEdit($message, $context->actor),
                'can_delete_for_all' => $deleteUntil !== null && now()->lte($deleteUntil),
                'delete_for_all_until' => $deleteUntil?->toISOString(),
            ];
        })->all();
    }

    public function starred(Context $context, Collection $messages): array
    {
        $messages->load('conversation.members');
        $chats = $messages->pluck('conversation')->filter()->unique('id');
        $ids = $chats->flatMap(fn (Conversation $chat) => $chat->members->pluck('actor'))
            ->uniqueStrict()->map([Context::class, 'decode'])->values()->all();
        $profiles = $this->preferences->profiles($context, $ids);
        $conversations = [];
        $rendered = [];

        foreach ($messages->groupBy('conversation_id') as $id => $entries) {
            $chat = $entries->first()->conversation;
            $own = $chat?->members->firstWhere('actor', $context->actor);
            if (! $own) {
                continue;
            }
            $members = $chat->members->map(function (Membership $member) use ($profiles, $context): array {
                $id = Context::decode($member->actor);

                return [
                    'id' => $id,
                    'name' => $profiles[$id]['name'] ?? __('inner-threads::widget.unknown_user'),
                    'avatar_url' => $profiles[$id]['avatar_url'] ?? null,
                    'is_me' => $member->actor === $context->actor,
                ];
            })->all();
            $peer = $chat->members->first(fn (Membership $member): bool => $member->actor !== $context->actor);
            $title = $chat->title;
            if ($chat->type === 'direct') {
                $name = $profiles[Context::decode(($peer ?? $own)->actor)]['name'] ?? __('inner-threads::widget.unknown_user');
                $title = $peer ? $name : __('inner-threads::widget.self_title', ['name' => $name]);
            }
            $conversations[$id] = ['id' => $chat->id, 'type' => $chat->type, 'members' => $members, 'title' => $title];
            // Membership may have changed since the initial starred query.
            $visible = new Collection($entries->filter(fn (Message $entry): bool => $entry->id > $own->visible_after)->all());
            foreach ($this->render($context, $chat, $own, $visible) as $message) {
                if ($message['starred']) {
                    $rendered[$message['id']] = $message;
                }
            }
        }

        return [
            'messages' => $messages->filter(fn (Message $entry): bool => isset($rendered[$entry->id]))
                ->map(function (Message $entry) use ($rendered, $conversations): array {
                    $message = $rendered[$entry->id];

                    return [
                        'id' => $entry->id,
                        'conversation_id' => $entry->conversation_id,
                        'conversation_title' => $conversations[$entry->conversation_id]['title'],
                        'sender_name' => $message['sender_name'],
                        'text' => mb_strimwidth($message['text'] ?? $entry->attachmentLabel(), 0, 180, '…'),
                        'created_at' => $message['created_at'],
                        'message' => $message,
                    ];
                })->values()->all(),
            'conversations' => (object) $conversations,
        ];
    }

    public function reactionDetails(Context $context, Message $message): array
    {
        $reactions = $message->reactions()->orderBy('id')->get();
        $ids = $reactions->pluck('actor')->map([Context::class, 'decode'])->all();
        $profiles = $this->preferences->profiles($context, $ids);

        return $reactions->map(function (Reaction $reaction) use ($context, $profiles): array {
            $profile = $profiles[Context::decode($reaction->actor)] ?? null;

            return [
                'emoji' => $reaction->emoji,
                'name' => $profile['name'] ?? __('inner-threads::widget.unknown_user'),
                'avatar_url' => $profile['avatar_url'] ?? null,
                'is_me' => $reaction->actor === $context->actor,
            ];
        })->all();
    }

    private function attachment(Attachment $attachment, bool $voice, ?array $metadata): array
    {
        $preview = route('inner-threads.attachments.preview', ['attachmentId' => $attachment->id], false);
        $type = $voice ? null : Attachments::previewType($attachment);

        return [
            'id' => $attachment->id,
            'name' => $attachment->name,
            'bytes' => $attachment->bytes,
            'mime_type' => $attachment->mime_type,
            'download_url' => route('inner-threads.attachments.download', ['attachmentId' => $attachment->id], false),
            'preview_url' => $type ? $preview : null,
            'preview_type' => $type,
            ...($voice ? [
                'audio_url' => Attachments::canPlay($attachment) ? $preview : null,
                'audio_duration_ms' => $metadata['duration_ms'] ?? null,
                'audio_waveform' => $metadata['waveform'] ?? [],
            ] : []),
        ];
    }

    public function receiptDetails(Context $context, Conversation $conversation, Message $message): array
    {
        $conversation->loadMissing('members');
        $members = $this->recipients($conversation, $message);
        $profiles = $this->preferences->profiles($context, $members->map(fn (Membership $member): string => Context::decode($member->actor))->all());
        $events = ReceiptEvent::query()->whereIn('membership_id', $members->modelKeys())
            ->where('after_id', '<', $message->id)->where('through_id', '>=', $message->id)
            ->get()->groupBy('membership_id');

        $details = ['read' => [], 'delivered' => []];
        foreach ($members as $member) {
            $id = Context::decode($member->actor);
            $profile = $profiles[$id] ?? null;
            if (! $profile) {
                continue;
            }

            $times = $events->get($member->id, collect())->keyBy('kind');
            foreach (array_keys($details) as $kind) {
                if ($member->{$kind.'_through'} >= $message->id) {
                    $details[$kind][] = [
                        'id' => $id,
                        'name' => $profile['name'],
                        'avatar_url' => $profile['avatar_url'] ?? null,
                        'recorded_at' => $times->get($kind)?->recorded_at->toISOString(),
                    ];
                }
            }
        }

        return $details;
    }

    private function recipients(Conversation $conversation, Message $message): Collection
    {
        return $conversation->members->filter(fn (Membership $member): bool => $member->actor !== $message->sender
            && $message->id > $member->joined_after);
    }

    private function receipts(Conversation $conversation, Message $message): array
    {
        $recipients = $this->recipients($conversation, $message);

        return [
            'recipients' => $recipients->count(),
            'delivered' => $recipients->where('delivered_through', '>=', $message->id)->count(),
            'read' => $recipients->where('read_through', '>=', $message->id)->count(),
        ];
    }
}
