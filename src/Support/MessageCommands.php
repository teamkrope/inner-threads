<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Throwable;
use TeamKrope\InnerThreads\Models\Attachment;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\LinkPreview;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Models\Reaction;
use TeamKrope\InnerThreads\Models\ReceiptEvent;

final class MessageCommands
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly BodyCipher $cipher,
        private readonly Attachments $attachments,
        private readonly Realtime $realtime,
        private readonly LinkPreviews $linkPreviews,
    ) {}

    /** @return array{Conversation, Membership, Message, bool, list<Message>} */
    public function send(Context $context, int $id, array $data): array
    {
        $files = [];
        try {
            [$conversation, $own, $message, $created, $actors, $messages] = DB::transaction(function () use ($context, $id, $data, &$files): array {
                [$conversation, $own] = $this->access->get($context, $id, true);
                $clientId = isset($data['client_id']) ? strtolower($data['client_id']) : null;
                $split = ! empty($data['split_attachments']);
                $documentsId = $clientId !== null && $split
                    ? Uuid::uuid5(Uuid::NAMESPACE_URL, 'inner-threads:documents:'.$clientId)->toString()
                    : null;
                if ($clientId !== null) {
                    $existing = $conversation->messages()->where('sender', $context->actor)->where('client_id', $clientId)->first();
                    if ($existing !== null) {
                        $this->access->message($own, $existing->id);

                        $messages = [$existing];
                        if ($documentsId !== null) {
                            $documents = $this->access->history($own)->where('sender', $context->actor)
                                ->where('client_id', $documentsId)->first();
                            if ($documents !== null) {
                                $messages[] = $documents;
                            }
                        }

                        return [$conversation, $own, $existing, false, [], $messages];
                    }
                }

                $text = $data['text'] ?? null;
                $voice = isset($data['voice_message']);
                $uploads = $voice ? [$data['voice_message']] : ($data['attachments'] ?? []);
                if ($text === null && $uploads === []) {
                    throw ValidationException::withMessages(['text' => 'Enter a message or attach a file.']);
                }

                $reply = $data['reply_to_id'] ?? null;
                if ($reply !== null) {
                    MessageRules::requireFeature('replies');
                    $quoted = $this->access->history($own)->whereNull('deleted_at')->whereNull('group_event')->find($reply);
                    if ($quoted === null) {
                        throw ValidationException::withMessages(['reply_to_id' => 'The quoted message is unavailable in this conversation.']);
                    }
                }

                $mentions = $this->mentions($conversation, $context, $data['mentions'] ?? [], (bool) ($data['mention_all'] ?? false));
                $message = $conversation->messages()->create([
                    ...$this->cipher->store($text),
                    'client_id' => $clientId,
                    'sender' => $context->actor,
                    'is_voice' => $voice,
                    'voice_metadata' => $voice && isset($data['voice_duration_ms']) ? [
                        'duration_ms' => (int) $data['voice_duration_ms'],
                        'waveform' => array_values(array_map('intval', $data['voice_waveform'] ?? [])),
                    ] : null,
                    'reply_to_id' => $reply,
                    'mentions' => $mentions,
                    'mention_all' => (bool) ($data['mention_all'] ?? false),
                ]);

                $documents = [];
                $hasMedia = false;
                foreach ($uploads as $upload) {
                    $file = $this->attachments->store($context, $id, $upload, $voice);
                    $files[] = $file;
                    if ($split && ! $voice && Attachments::mediaType($file['mime_type']) === null) {
                        $documents[] = $file;
                    } else {
                        $message->attachments()->create($file);
                        $hasMedia = true;
                    }
                }

                $messages = [$message];
                $last = $message;
                if ($hasMedia && $documents !== []) {
                    $last = $conversation->messages()->create([
                        ...$this->cipher->store(null),
                        'client_id' => $documentsId,
                        'sender' => $context->actor,
                        'is_voice' => false,
                    ]);
                    $messages[] = $last;
                }
                foreach ($documents as $document) {
                    $last->attachments()->create($document);
                }

                $this->linkPreviews->save($context, $message, $data);
                $conversation->update(['last_message_id' => $last->id]);

                return [$conversation, $own, $message, true, $conversation->members()->pluck('actor')->all(), $messages];
            });
        } catch (Throwable $exception) {
            $this->attachments->remove($files);
            throw $exception;
        }

        $this->realtime->signal($context->workspace, $actors, $id, 'message', $messages[array_key_last($messages)]->id);

        return [$conversation, $own, $message, $created, $messages];
    }

    /** @return array{Conversation, Membership, Message} */
    public function edit(Context $context, int $id, int $messageId, array $data): array
    {
        [$conversation, $own, $message, $actors] = DB::transaction(function () use ($context, $id, $messageId, $data): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            $message = $this->access->message($own, $messageId);
            abort_unless(MessageRules::canEdit($message, $context->actor), 403);

            $mentions = $message->mentions;
            $mentionAll = $message->mention_all;
            if (array_key_exists('mentions', $data) || array_key_exists('mention_all', $data)) {
                $mentionAll = (bool) ($data['mention_all'] ?? false);
                $mentions = $this->mentions($conversation, $context, $data['mentions'] ?? [], $mentionAll);
            }

            $message->update([
                ...$this->cipher->store($data['text']),
                'mentions' => $mentions,
                'mention_all' => $mentionAll,
                'edited_at' => now(),
            ]);
            $this->linkPreviews->save($context, $message, $data, editing: true);

            return [$conversation, $own, $message, $conversation->members()->pluck('actor')->all()];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'edit', $messageId);

        return [$conversation, $own, $message];
    }

    public function delete(Context $context, int $id, int $messageId, string $type): void
    {
        $this->deleteMany($context, $id, [$messageId], $type);
    }

    /** @param list<int> $messageIds */
    public function deleteMany(Context $context, int $id, array $messageIds, string $type): void
    {
        $forMe = $type === 'me';

        [$actors, $changed] = DB::transaction(function () use ($context, $id, $messageIds, $forMe): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            $messages = $this->access->history($own, includeHidden: $forMe)->whereNull('group_event')->whereKey($messageIds)->get();
            abort_unless($messages->count() === count($messageIds), 404);

            if ($forMe) {
                MessageRules::requireFeature('delete_for_me');
                $inserted = DB::table('tkit_hidden_messages')->insertOrIgnore(array_map(fn (int $messageId): array => [
                    'message_id' => $messageId,
                    'actor' => $context->actor,
                ], $messageIds));
                DB::table('tkit_starred_messages')->where('membership_id', $own->id)->whereIn('message_id', $messageIds)->delete();

                return [[$context->actor], $inserted > 0 ? $messageIds : []];
            }

            abort_unless(MessageRules::enabled('delete_for_all'), 403);
            $now = now();
            foreach ($messages as $message) {
                abort_unless($message->sender === $context->actor, 403);
                if ($message->deleted_at !== null) {
                    continue;
                }
                $expires = MessageRules::deleteExpiresAt($message, $context->actor);
                abort_unless($expires !== null && $now->lte($expires), 403);
            }

            $changed = $messages->whereNull('deleted_at')->modelKeys();
            if ($changed === []) {
                return [[], []];
            }

            $files = Attachment::query()->whereIn('message_id', $changed)->get(['disk', 'path'])
                ->map(fn (Attachment $file): array => $file->getAttributes())->all();
            Attachment::query()->whereIn('message_id', $changed)->delete();
            Reaction::query()->whereIn('message_id', $changed)->delete();
            LinkPreview::query()->whereKey($changed)->delete();
            DB::table('tkit_starred_messages')->whereIn('message_id', $changed)->delete();
            Message::query()->whereKey($changed)->update([
                'body' => null,
                'encrypted' => false,
                'mentions' => null,
                'mention_all' => null,
                'reply_to_id' => null,
                'voice_metadata' => null,
                'deleted_at' => $now,
            ]);
            DB::afterCommit(fn () => $this->attachments->remove($files));

            return [$conversation->members()->pluck('actor')->all(), $changed];
        }, 3);

        if ($changed !== []) {
            $this->realtime->signal($context->workspace, $actors, $id, $forMe ? 'hide' : 'delete',
                count($changed) === 1 ? $changed[0] : null, count($changed) > 1 ? $changed : []);
        }
    }

    public function star(Context $context, int $id, int $messageId, bool $starred): void
    {
        DB::transaction(function () use ($context, $id, $messageId, $starred): void {
            [, $own] = $this->access->get($context, $id, true);
            $this->access->history($own)->whereNull('deleted_at')->whereNull('group_event')->findOrFail($messageId);
            $key = ['membership_id' => $own->id, 'message_id' => $messageId];
            $stars = DB::table('tkit_starred_messages');

            if ($starred) {
                $stars->insertOrIgnore($key);
            } else {
                $stars->where($key)->delete();
            }
        }, 3);
    }

    /** @return array{Conversation, Membership, Message} */
    public function react(Context $context, int $id, int $messageId, ?string $emoji): array
    {
        MessageRules::requireFeature('reactions');

        [$conversation, $own, $message, $actors] = DB::transaction(function () use ($context, $id, $messageId, $emoji): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            $message = $this->access->message($own, $messageId);
            abort_if($message->deleted_at !== null || $message->group_event !== null, 404);

            if ($emoji === null) {
                $message->reactions()->where('actor', $context->actor)->delete();
            } else {
                $message->reactions()->updateOrCreate(['actor' => $context->actor], ['emoji' => $emoji]);
            }

            return [$conversation, $own, $message, $conversation->members()->pluck('actor')->all()];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'reaction', $messageId);

        return [$conversation, $own, $message];
    }

    public function acknowledgeDelivery(Context $context, array $messageIds): void
    {
        $targets = $this->access->unreadMessages($context, null)
            ->whereIn('tkit_messages.id', $messageIds)
            ->whereColumn('tkit_messages.id', '>', 'own.delivered_through')
            ->groupBy('tkit_messages.conversation_id')
            ->select('tkit_messages.conversation_id')->selectRaw('MAX(tkit_messages.id) as message_id')
            ->pluck('message_id', 'conversation_id');

        foreach ($targets as $conversationId => $messageId) {
            try {
                $this->receipt($context, (int) $conversationId, ['delivered_through' => (int) $messageId]);
            } catch (ModelNotFoundException) {
                // A conversation or message may become unavailable after the inbox sync.
            }
        }
    }

    public function receipt(Context $context, int $id, array $data): array
    {
        [$own, $actors] = DB::transaction(function () use ($context, $id, $data): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            foreach (array_unique($data) as $target) {
                $this->access->message($own, (int) $target);
            }

            $own->read_through = max($own->read_through, (int) ($data['read_through'] ?? 0));
            $own->delivered_through = max($own->delivered_through, $own->read_through, (int) ($data['delivered_through'] ?? 0));
            $recorded = MessageRules::enabled('receipts');
            $events = [];
            if ($recorded) {
                $now = now();
                foreach (['read', 'delivered'] as $kind) {
                    $field = $kind.'_through';
                    if ($own->isDirty($field)) {
                        $events[] = [
                            'membership_id' => $own->id,
                            'kind' => $kind,
                            'after_id' => (int) $own->getOriginal($field),
                            'through_id' => $own->{$field},
                            'recorded_at' => $now,
                        ];
                    }
                }
            }
            $own->save();

            if ($events !== []) {
                ReceiptEvent::query()->insert($events);
            }

            return [$own, $events !== [] ? $conversation->members()->pluck('actor')->all() : []];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'receipt');

        return ['read_through' => $own->read_through, 'delivered_through' => $own->delivered_through];
    }

    private function mentions(Conversation $conversation, Context $context, array $ids, bool $everyone): array
    {
        if ($ids === [] && ! $everyone) {
            return [];
        }
        MessageRules::requireFeature('mentions');
        abort_unless($conversation->type === 'group', 422, 'Mentions are available in group conversations.');

        $members = $conversation->members()->where('actor', '!=', $context->actor)->pluck('actor')->all();
        if ($everyone) {
            return $members;
        }

        $actors = array_map([Context::class, 'encode'], $ids);
        if (array_diff($actors, $members) !== []) {
            throw ValidationException::withMessages(['mentions' => 'Mention only current members of this group.']);
        }

        return $actors;
    }
}
