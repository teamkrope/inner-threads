<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;
use TeamKrope\InnerThreads\Models\Conversation;
use TeamKrope\InnerThreads\Models\Membership;
use TeamKrope\InnerThreads\Models\Message;

final class MessageCommands
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly BodyCipher $cipher,
        private readonly Attachments $attachments,
        private readonly Realtime $realtime,
    ) {}

    /** @return array{Conversation, Membership, Message, bool} */
    public function send(Context $context, int $id, array $data): array
    {
        $files = [];
        try {
            [$conversation, $own, $message, $created, $actors] = DB::transaction(function () use ($context, $id, $data, &$files): array {
                [$conversation, $own] = $this->access->get($context, $id, true);
                $clientId = isset($data['client_id']) ? strtolower($data['client_id']) : null;
                if ($clientId !== null) {
                    $existing = $conversation->messages()->where('sender', $context->actor)->where('client_id', $clientId)->first();
                    if ($existing !== null) {
                        $this->access->message($own, $existing->id);

                        return [$conversation, $own, $existing, false, []];
                    }
                }

                $text = $data['text'] ?? null;
                $uploads = $data['attachments'] ?? [];
                if ($text === null && $uploads === []) {
                    throw ValidationException::withMessages(['text' => 'Enter a message or attach a file.']);
                }

                $reply = $data['reply_to_id'] ?? null;
                if ($reply !== null) {
                    MessageRules::requireFeature('replies');
                    $quoted = $this->access->history($own)->whereNull('deleted_at')->find($reply);
                    if ($quoted === null) {
                        throw ValidationException::withMessages(['reply_to_id' => 'The quoted message is unavailable in this conversation.']);
                    }
                }

                $mentions = $this->mentions($conversation, $context, $data['mentions'] ?? [], (bool) ($data['mention_all'] ?? false));
                $message = $conversation->messages()->create([
                    ...$this->cipher->store($text),
                    'client_id' => $clientId,
                    'sender' => $context->actor,
                    'reply_to_id' => $reply,
                    'mentions' => $mentions,
                ]);

                foreach ($uploads as $upload) {
                    $file = $this->attachments->store($context, $id, $upload);
                    $files[] = $file;
                    $message->attachments()->create($file);
                }

                $conversation->update(['last_message_id' => $message->id]);

                return [$conversation, $own, $message, true, $conversation->members()->pluck('actor')->all()];
            });
        } catch (Throwable $exception) {
            $this->attachments->remove($files);
            throw $exception;
        }

        $this->realtime->signal($context->workspace, $actors, $id, 'message', $message->id);

        return [$conversation, $own, $message, $created];
    }

    /** @return array{Conversation, Membership, Message} */
    public function edit(Context $context, int $id, int $messageId, array $data): array
    {
        [$conversation, $own, $message, $actors] = DB::transaction(function () use ($context, $id, $messageId, $data): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            $message = $this->access->message($own, $messageId);
            abort_unless(MessageRules::canEdit($message, $context->actor), 403);

            $mentions = $message->mentions;
            if (array_key_exists('mentions', $data) || array_key_exists('mention_all', $data)) {
                $mentions = $this->mentions($conversation, $context, $data['mentions'] ?? [], (bool) ($data['mention_all'] ?? false));
            }

            $message->update([
                ...$this->cipher->store($data['text']),
                'mentions' => $mentions,
                'edited_at' => now(),
            ]);

            return [$conversation, $own, $message, $conversation->members()->pluck('actor')->all()];
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, 'edit', $messageId);

        return [$conversation, $own, $message];
    }

    public function delete(Context $context, int $id, int $messageId, string $type): void
    {
        $actors = DB::transaction(function () use ($context, $id, $messageId, $type): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            $message = $this->access->message($own, $messageId);
            if ($type === 'me') {
                MessageRules::requireFeature('delete_for_me');
                DB::table('inner_threads_hidden_messages')->insertOrIgnore(['message_id' => $messageId, 'actor' => $context->actor]);

                return [$context->actor];
            }

            abort_unless(MessageRules::canDelete($message, $context->actor), 403);
            $files = $message->attachments()->get(['disk', 'path'])->map(fn ($file): array => $file->getAttributes())->all();
            $message->attachments()->delete();
            $message->reactions()->delete();
            $message->update([
                'body' => null,
                'encrypted' => false,
                'mentions' => null,
                'reply_to_id' => null,
                'deleted_at' => now(),
            ]);
            DB::afterCommit(fn () => $this->attachments->remove($files));

            return $conversation->members()->pluck('actor')->all();
        }, 3);
        $this->realtime->signal($context->workspace, $actors, $id, $type === 'me' ? 'hide' : 'delete', $messageId);
    }

    /** @return array{Conversation, Membership, Message} */
    public function react(Context $context, int $id, int $messageId, ?string $emoji): array
    {
        MessageRules::requireFeature('reactions');

        [$conversation, $own, $message, $actors] = DB::transaction(function () use ($context, $id, $messageId, $emoji): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            $message = $this->access->message($own, $messageId);
            abort_if($message->deleted_at !== null, 404);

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

    public function receipt(Context $context, int $id, array $data): array
    {
        [$own, $actors] = DB::transaction(function () use ($context, $id, $data): array {
            [$conversation, $own] = $this->access->get($context, $id, true);
            foreach (array_unique($data) as $target) {
                $this->access->message($own, (int) $target);
            }

            $own->read_through = max($own->read_through, (int) ($data['read_through'] ?? 0));
            $own->delivered_through = max($own->delivered_through, $own->read_through, (int) ($data['delivered_through'] ?? 0));
            $changed = $own->isDirty(['read_through', 'delivered_through']);
            $own->save();

            return [$own, $changed && MessageRules::enabled('receipts') ? $conversation->members()->pluck('actor')->all() : []];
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
