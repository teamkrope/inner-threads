<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ConversationAccess;
use TeamKrope\InnerThreads\Support\ConversationCommands;
use TeamKrope\InnerThreads\Support\ConversationView;

final class ConversationController
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly ConversationCommands $commands,
        private readonly ConversationView $view,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['cursor' => ['nullable', 'string', 'max:500']]);
        $context = Context::fromRequest($request);
        $limit = max(1, min(60, (int) config('inner-threads.messages.inbox_page_size')));
        $cursor = null;
        if (isset($data['cursor'])) {
            try {
                $cursor = Cursor::fromEncoded($data['cursor']);
                $valid = $cursor?->pointsToNextItems()
                    && is_int($cursor->parameter('last_message_id'))
                    && is_int($cursor->parameter('id'));
            } catch (Throwable) {
                $valid = false;
            }

            if (! $valid) {
                throw ValidationException::withMessages(['cursor' => 'Use the next_cursor returned by the inbox.']);
            }
        }

        $page = $this->access->inbox($context)->orderByDesc('last_message_id')->orderByDesc('id')
            ->cursorPaginate($limit, ['*'], 'cursor', $cursor);

        return response()->json([
            ...$this->view->inbox($context, $page->getCollection()),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, int $conversationId): JsonResponse
    {
        $context = Context::fromRequest($request);
        [$conversation] = $this->access->get($context, $conversationId);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function direct(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'string', 'regex:'.Context::ID_PATTERN]]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->direct($context, $data['user_id']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function group(Request $request): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:100'], ...$this->peopleRules()]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->group($context, $data['title'], $data['user_ids']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)], 201);
    }

    public function rename(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:100']]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->rename($context, $conversationId, $data['title']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function addMembers(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate($this->peopleRules());
        $context = Context::fromRequest($request);
        $conversation = $this->commands->addMembers($context, $conversationId, $data['user_ids']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function role(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'regex:'.Context::ID_PATTERN],
            'role' => ['required', Rule::in(['owner', 'admin', 'member'])],
        ]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->role($context, $conversationId, $data['user_id'], $data['role']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function removeMember(Request $request, int $conversationId): Response
    {
        $data = $request->validate(['user_id' => ['nullable', 'string', 'regex:'.Context::ID_PATTERN]]);
        $this->commands->removeMember(Context::fromRequest($request), $conversationId, $data['user_id'] ?? null);

        return response()->noContent();
    }

    public function archive(Request $request, int $conversationId): Response
    {
        $this->commands->archive(Context::fromRequest($request), $conversationId);

        return response()->noContent();
    }

    public function preferences(Request $request, int $conversationId): Response
    {
        $data = $request->validate(['muted' => ['required', 'boolean']]);
        $this->commands->mute(Context::fromRequest($request), $conversationId, (bool) $data['muted']);

        return response()->noContent();
    }

    private function peopleRules(): array
    {
        return [
            'user_ids' => ['required', 'array', 'min:1', 'max:199'],
            'user_ids.*' => ['required', 'string', 'distinct:strict', 'regex:'.Context::ID_PATTERN],
        ];
    }
}
