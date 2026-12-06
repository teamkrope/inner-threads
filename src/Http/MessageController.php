<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use TeamKrope\InnerThreads\Support\Attachments;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ConversationAccess;
use TeamKrope\InnerThreads\Support\MessageCommands;
use TeamKrope\InnerThreads\Support\MessageRules;
use TeamKrope\InnerThreads\Support\MessageView;
use TeamKrope\InnerThreads\Support\PublicWeb;

final class MessageController
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly MessageCommands $commands,
        private readonly MessageView $view,
    ) {}

    public function index(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate([
            'before' => ['nullable', 'integer', 'min:1', 'prohibits:after'],
            'after' => ['nullable', 'integer', 'min:1', 'prohibits:before'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'snapshot' => ['sometimes', 'nullable', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $context = Context::fromRequest($request);
        [$conversation, $own] = $this->access->get($context, $conversationId);
        $limit = (int) ($data['limit'] ?? max(1, min(100, (int) config('inner-threads.messages.page_size'))));
        $forward = isset($data['after']);
        $messages = $this->access->history($own)
            ->when(isset($data['before']), fn (Builder $query) => $query->where('id', '<', $data['before']))
            ->when($forward, fn (Builder $query) => $query->where('id', '>', $data['after']))
            ->orderBy('id', $forward ? 'asc' : 'desc')->limit($limit + 1)->get();
        $more = $messages->count() > $limit;
        $visible = $messages->take($limit);
        if (! $forward) {
            $visible = $visible->reverse()->values();
        }

        $page = [
            'messages' => $this->view->render($context, $conversation, $own, $visible),
            'next_before' => $more && ! $forward ? $visible->first()->id : null,
            'next_after' => $more && $forward ? $visible->last()->id : null,
        ];

        if (! $forward && ! isset($data['before']) && array_key_exists('snapshot', $data)) {
            $response = response()->json($page);
            $snapshot = hash('sha256', $response->getContent());
            if ($snapshot === ($data['snapshot'] ?? null)) {
                return response()->json(['unchanged' => true, 'snapshot' => $snapshot]);
            }

            return $response->setData([...$page, 'snapshot' => $snapshot]);
        }

        return response()->json($page);
    }

    public function show(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        $context = Context::fromRequest($request);
        [$conversation, $own] = $this->access->get($context, $conversationId);
        $message = $this->access->message($own, $messageId);

        return response()->json(['message' => $this->view->render($context, $conversation, $own, new Collection([$message]))[0]]);
    }

    public function starred(Request $request): JsonResponse
    {
        $data = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $context = Context::fromRequest($request);
        $limit = 30;
        $messages = $this->access->starred($context)
            ->when(isset($data['before']), fn (Builder $query) => $query->where('tkit_messages.id', '<', $data['before']))
            ->orderByDesc('tkit_messages.id')->limit($limit + 1)->get();
        $page = $messages->take($limit);

        return response()->json([
            ...$this->view->starred($context, $page),
            'next_before' => $messages->count() > $limit ? $page->last()->id : null,
        ]);
    }

    public function star(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        $data = $request->validate(['starred' => ['required', 'boolean']]);
        $starred = (bool) $data['starred'];
        $this->commands->star(Context::fromRequest($request), $conversationId, $messageId, $starred);

        return response()->json(['starred' => $starred]);
    }

    public function receiptDetails(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        MessageRules::requireFeature('receipts');
        $context = Context::fromRequest($request);
        [$conversation, $own] = $this->access->get($context, $conversationId);
        $message = $this->access->message($own, $messageId);
        abort_unless($message->sender === $context->actor && $message->deleted_at === null && $message->group_event === null, 404);

        return response()->json($this->view->receiptDetails($context, $conversation, $message));
    }

    public function store(Request $request, int $conversationId): JsonResponse
    {
        $maxFiles = Attachments::maxFiles();
        $kilobytes = Attachments::maxKilobytes();
        $types = config('inner-threads.attachments.allowed_mime_types', []);
        $attachmentRules = ['required', 'file', 'max:'.$kilobytes];
        if ($types) {
            $attachmentRules[] = 'mimetypes:'.implode(',', $types);
        }
        $data = $request->validate([
            'text' => $this->textRule(false),
            'client_id' => ['nullable', 'uuid'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
            'link_preview_url' => ['nullable', 'string', 'max:'.PublicWeb::URL_LIMIT],
            'split_attachments' => ['sometimes', 'boolean'],
            'attachment_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.$maxFiles],
            'attachments' => ['nullable', 'array', 'max:'.$maxFiles],
            'attachments.*' => $attachmentRules,
            'voice_message' => ['sometimes', 'required', 'file', 'max:'.$kilobytes, 'prohibits:text,attachments'],
            'voice_duration_ms' => ['exclude_without:voice_message', 'nullable', 'integer', 'between:1,600000'],
            'voice_waveform' => ['exclude_without:voice_message', 'nullable', 'array', 'max:32'],
            'voice_waveform.*' => ['integer', 'between:0,100'],
            ...$this->mentionRules(),
        ]);
        if (isset($data['attachment_count']) && (int) $data['attachment_count'] !== count($data['attachments'] ?? [])) {
            throw ValidationException::withMessages(['attachments' => __('inner-threads::widget.upload_batch_incomplete')]);
        }
        $context = Context::fromRequest($request);
        $data['text'] = isset($data['text']) && trim($data['text']) !== '' ? $data['text'] : null;
        if (! empty($data['attachments'])) {
            MessageRules::requireFeature('attachments');
        }
        if (isset($data['voice_message'])) {
            MessageRules::requireFeature('voice_messages');
        }
        [$conversation, $own, , $created, $messages] = $this->commands->send($context, $conversationId, $data);
        $rendered = $this->view->render($context, $conversation, $own, new Collection($messages));

        return response()->json([
            'message' => $rendered[0],
            ...(! empty($data['split_attachments']) ? ['messages' => $rendered] : []),
        ], $created ? 201 : 200);
    }

    public function edit(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        MessageRules::requireFeature('editing');
        $data = $request->validate([
            'text' => $this->textRule(true),
            'link_preview_url' => ['nullable', 'string', 'max:'.PublicWeb::URL_LIMIT],
            ...$this->mentionRules(),
        ]);
        $context = Context::fromRequest($request);
        [$conversation, $own, $message] = $this->commands->edit($context, $conversationId, $messageId, $data);

        return response()->json(['message' => $this->view->render($context, $conversation, $own, new Collection([$message]))[0]]);
    }

    public function delete(Request $request, int $conversationId, int $messageId): Response
    {
        $data = $request->validate(['scope' => ['required', Rule::in(['me', 'everyone'])]]);
        $this->commands->delete(Context::fromRequest($request), $conversationId, $messageId, $data['scope']);

        return response()->noContent();
    }

    public function deleteMany(Request $request, int $conversationId): Response
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['me', 'everyone'])],
            'message_ids' => ['required', 'array', 'min:1', 'max:'.MessageRules::MAX_DELETE_BATCH],
            'message_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $this->commands->deleteMany(Context::fromRequest($request), $conversationId, array_values(array_map('intval', $data['message_ids'])), $data['scope']);

        return response()->noContent();
    }

    public function react(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        $data = $request->validate([
            'emoji' => ['present', 'nullable', 'string', 'max:32', Rule::in(config('inner-threads.messages.reactions'))],
        ]);
        $context = Context::fromRequest($request);
        [$conversation, $own, $message] = $this->commands->react($context, $conversationId, $messageId, $data['emoji']);

        return response()->json(['message' => $this->view->render($context, $conversation, $own, new Collection([$message]))[0]]);
    }

    public function reactionDetails(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        MessageRules::requireFeature('reactions');
        $context = Context::fromRequest($request);
        [, $own] = $this->access->get($context, $conversationId);
        $message = $this->access->message($own, $messageId);
        abort_unless($message->deleted_at === null && $message->group_event === null, 404);

        return response()->json(['reactions' => $this->view->reactionDetails($context, $message)]);
    }

    public function acknowledgeDelivery(Request $request): Response
    {
        MessageRules::requireFeature('receipts');
        $data = $request->validate([
            'message_ids' => ['required', 'array', 'max:'.MessageRules::MAX_DELIVERY_BATCH],
            'message_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $this->commands->acknowledgeDelivery(Context::fromRequest($request), $data['message_ids']);

        return response()->noContent();
    }

    public function receipt(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate([
            'read_through' => ['required_without:delivered_through', 'nullable', 'integer', 'min:1'],
            'delivered_through' => ['required_without:read_through', 'nullable', 'integer', 'min:1'],
        ]);

        $context = Context::fromRequest($request);
        $receipt = $this->commands->receipt(
            $context,
            $conversationId,
            array_filter($data, fn ($id): bool => $id !== null),
        );
        if (isset($data['read_through'])) {
            $receipt['unread_count'] = $this->access->unreadMessages($context, null)
                ->where('tkit_messages.conversation_id', $conversationId)->count();
        }

        return response()->json($receipt);
    }

    private function textRule(bool $required): array
    {
        $max = max(1, min(100000, (int) config('inner-threads.messages.max_length')));

        return [$required ? 'required' : 'nullable', 'string', 'max:'.$max];
    }

    private function mentionRules(): array
    {
        return [
            'mentions' => ['sometimes', 'array', 'max:199'],
            'mentions.*' => ['required', 'string', 'regex:'.Context::ID_PATTERN, 'distinct:strict'],
            'mention_all' => ['sometimes', 'boolean'],
        ];
    }
}
