<?php

declare(strict_types=1);

namespace Unknown017\Messages\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Unknown017\Messages\Support\Context;
use Unknown017\Messages\Support\ConversationAccess;
use Unknown017\Messages\Support\MessageCommands;
use Unknown017\Messages\Support\MessageRules;
use Unknown017\Messages\Support\MessageView;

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
        ]);
        $context = Context::fromRequest($request);
        [$conversation, $own] = $this->access->get($context, $conversationId);
        $limit = (int) ($data['limit'] ?? max(1, min(100, (int) config('unknown017-messages.messages.page_size'))));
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

        return response()->json([
            'messages' => $this->view->render($context, $conversation, $own, $visible),
            'next_before' => $more && ! $forward ? $visible->first()->id : null,
            'next_after' => $more && $forward ? $visible->last()->id : null,
        ]);
    }

    public function show(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        $context = Context::fromRequest($request);
        [$conversation, $own] = $this->access->get($context, $conversationId);
        $message = $this->access->message($own, $messageId);

        return response()->json(['message' => $this->view->render($context, $conversation, $own, new Collection([$message]))[0]]);
    }

    public function store(Request $request, int $conversationId): JsonResponse
    {
        $maxFiles = max(1, min(10, (int) config('unknown017-messages.attachments.max_files')));
        $kilobytes = max(1, (int) config('unknown017-messages.attachments.max_kilobytes'));
        $types = implode(',', config('unknown017-messages.attachments.allowed_mime_types'));
        $data = $request->validate([
            'text' => $this->textRule(false),
            'client_id' => ['nullable', 'uuid'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
            'attachments' => ['nullable', 'array', 'max:'.$maxFiles],
            'attachments.*' => ['required', 'file', 'max:'.$kilobytes, 'mimetypes:'.$types],
            ...$this->mentionRules(),
        ]);
        $context = Context::fromRequest($request);
        $data['text'] = isset($data['text']) && trim($data['text']) !== '' ? $data['text'] : null;
        if (! empty($data['attachments'])) {
            MessageRules::requireFeature('attachments');
        }
        [$conversation, $own, $message, $created] = $this->commands->send($context, $conversationId, $data);

        return response()->json(['message' => $this->view->render($context, $conversation, $own, new Collection([$message]))[0]], $created ? 201 : 200);
    }

    public function edit(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        MessageRules::requireFeature('editing');
        $data = $request->validate(['text' => $this->textRule(true), ...$this->mentionRules()]);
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

    public function react(Request $request, int $conversationId, int $messageId): JsonResponse
    {
        $data = $request->validate([
            'emoji' => ['present', 'nullable', 'string', 'max:32', Rule::in(config('unknown017-messages.messages.reactions'))],
        ]);
        $context = Context::fromRequest($request);
        [$conversation, $own, $message] = $this->commands->react($context, $conversationId, $messageId, $data['emoji']);

        return response()->json(['message' => $this->view->render($context, $conversation, $own, new Collection([$message]))[0]]);
    }

    public function receipt(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate([
            'read_through' => ['required_without:delivered_through', 'nullable', 'integer', 'min:1'],
            'delivered_through' => ['required_without:read_through', 'nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->commands->receipt(
            Context::fromRequest($request),
            $conversationId,
            array_filter($data, fn ($id): bool => $id !== null),
        ));
    }

    private function textRule(bool $required): array
    {
        $max = max(1, min(100000, (int) config('unknown017-messages.messages.max_length')));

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
