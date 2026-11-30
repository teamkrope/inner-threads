<?php

declare(strict_types=1);

namespace Unknown017\Messages\Support;

use Illuminate\Database\Eloquent\Collection;
use Unknown017\Messages\Contracts\UserDirectory;
use Unknown017\Messages\Models\Attachment;
use Unknown017\Messages\Models\Conversation;
use Unknown017\Messages\Models\Membership;
use Unknown017\Messages\Models\Message;
use Unknown017\Messages\Models\Reaction;

final class MessageView
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly BodyCipher $cipher,
    ) {}

    public function render(Context $context, Conversation $conversation, Membership $membership, Collection $messages): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $messages->load(['attachments', 'reactions', 'replyTo' => fn ($query) => $query
            ->where('conversation_id', $conversation->id)
            ->where('id', '>', $membership->visible_after)
            ->notHiddenFor($context->actor)]);
        $authors = $messages->flatMap(fn (Message $message): array => array_filter([$message->sender, $message->replyTo?->sender]))
            ->uniqueStrict()->map([Context::class, 'decode'])->values()->all();
        $profiles = $this->directory->profiles($context, $authors);
        $conversation->loadMissing('members');

        return $messages->map(function (Message $message) use ($context, $profiles, $conversation): array {
            $deleted = $message->deleted_at !== null;
            $sender = Context::decode($message->sender);
            $reply = $deleted ? null : $message->replyTo;

            return [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'client_id' => $message->sender === $context->actor ? $message->client_id : null,
                'sender_id' => $sender,
                'sender_name' => $profiles[$sender]['name'] ?? __('unknown017-messages::widget.unknown_user'),
                'sender_avatar_url' => $profiles[$sender]['avatar_url'] ?? null,
                'is_mine' => $message->sender === $context->actor,
                'text' => $deleted ? null : $this->cipher->read($message),
                'created_at' => $message->created_at->toISOString(),
                'edited_at' => $message->edited_at?->toISOString(),
                'deleted_at' => $message->deleted_at?->toISOString(),
                'mentions' => $deleted ? [] : array_map([Context::class, 'decode'], $message->mentions ?? []),
                'reply_to' => $reply ? [
                    'id' => $reply->id,
                    'sender_name' => $profiles[Context::decode($reply->sender)]['name'] ?? __('unknown017-messages::widget.unknown_user'),
                    'text' => $reply->deleted_at
                        ? __('unknown017-messages::widget.message_deleted')
                        : mb_substr($this->cipher->read($reply) ?? __('unknown017-messages::widget.attachment'), 0, 140),
                ] : null,
                'attachments' => $deleted || ! MessageRules::enabled('attachments')
                    ? []
                    : $message->attachments->map(fn (Attachment $attachment): array => $this->attachment($attachment))->all(),
                'reactions' => $deleted || ! MessageRules::enabled('reactions') ? [] : $message->reactions
                    ->groupBy('emoji')->map(fn ($items, string $emoji): array => [
                        'emoji' => $emoji,
                        'count' => $items->count(),
                        'mine' => $items->contains(fn (Reaction $reaction): bool => $reaction->actor === $context->actor),
                    ])->values()->all(),
                'receipts' => $deleted || $message->sender !== $context->actor || ! MessageRules::enabled('receipts')
                    ? null
                    : $this->receipts($conversation, $message),
                'can_edit' => MessageRules::canEdit($message, $context->actor),
                'can_delete_for_all' => MessageRules::canDelete($message, $context->actor),
            ];
        })->all();
    }

    private function attachment(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->name,
            'bytes' => $attachment->bytes,
            'mime_type' => $attachment->mime_type,
            'download_url' => route('unknown017.messages.attachments.download', ['attachmentId' => $attachment->id], false),
            'preview_url' => Attachments::canPreview($attachment)
                ? route('unknown017.messages.attachments.preview', ['attachmentId' => $attachment->id], false)
                : null,
        ];
    }

    private function receipts(Conversation $conversation, Message $message): array
    {
        $recipients = $conversation->members->filter(fn (Membership $member): bool => $member->actor !== $message->sender
            && $message->id > $member->joined_after);

        return [
            'recipients' => $recipients->count(),
            'delivered' => $recipients->where('delivered_through', '>=', $message->id)->count(),
            'read' => $recipients->where('read_through', '>=', $message->id)->count(),
        ];
    }
}
