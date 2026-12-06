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
use TeamKrope\InnerThreads\Support\MessageRules;
use TeamKrope\InnerThreads\Support\ProfilePreferences;

final class ConversationController
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly ConversationCommands $commands,
        private readonly ConversationView $view,
        private readonly ProfilePreferences $preferences,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cursor' => ['nullable', 'string', 'max:500'],
            'archived' => ['sometimes', 'boolean'],
            'unread' => ['sometimes', 'boolean'],
            'include_self' => ['sometimes', 'boolean'],
            'sync_unread' => ['sometimes', 'boolean'],
            'sync_delivery' => ['sometimes', 'boolean'],
            'notifications' => ['sometimes', 'boolean'],
            'notifications_after' => ['nullable', 'integer', 'min:0'],
        ]);
        $context = Context::fromRequest($request);
        $unread = (bool) ($data['unread'] ?? false);
        $archived = ! $unread && (bool) ($data['archived'] ?? false);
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

        $inbox = $this->access->inbox($context, $archived);
        if ($unread) {
            $inbox->whereIn('id', $this->access->unreadMessages($context)->select('tkit_messages.conversation_id'));
        }
        $page = $inbox->orderByDesc('last_message_id')->orderByDesc('id')
            ->cursorPaginate($limit, ['*'], 'cursor', $cursor);
        $notifications = $cursor === null && ! $archived && ! $unread
            && ($data['notifications'] ?? false) && MessageRules::enabled('browser_notifications');
        $after = isset($data['notifications_after']) ? (int) $data['notifications_after'] : null;
        if ($notifications) {
            $preference = $this->preferences->notificationPreferences($context);
            $notifications = ! $preference?->notifications_muted;
            if ($after !== null) {
                $after = max($after, (int) $preference?->notification_suppressed_through);
            }
        }

        $result = $this->view->inbox(
            $context, $page->getCollection(), $archived,
            notifications: $notifications, after: $after,
            syncUnread: $cursor === null && ($data['sync_unread'] ?? false),
            syncDelivery: $cursor === null && ($data['sync_delivery'] ?? false) && MessageRules::enabled('receipts'),
        );
        $result['next_cursor'] = $page->nextCursor()?->encode();
        if (! $archived && ! $unread && $cursor === null && ($data['include_self'] ?? false)) {
            $self = collect($result['conversations'])->firstWhere('is_self', true);
            if ($self === null) {
                $existing = $this->commands->existingDirect($context, $context->id);
                $self = $existing ? $this->view->detail($context, $existing) : null;
            }
            $result['self_conversation'] = $self;
        }

        return response()->json($result);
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

    public function existingDirect(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'string', 'regex:'.Context::ID_PATTERN]]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->existingDirect($context, $data['user_id']);

        return response()->json(['conversation' => $conversation ? $this->view->detail($context, $conversation) : null]);
    }

    public function group(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:'.ConversationCommands::MAX_GROUP_TITLE_LENGTH],
            ...$this->peopleRules(),
        ]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->group($context, $data['title'], $data['user_ids']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)], 201);
    }

    public function rename(Request $request, int $conversationId): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:'.ConversationCommands::MAX_GROUP_TITLE_LENGTH]]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->rename($context, $conversationId, $data['title']);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function storePhoto(Request $request, int $conversationId): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'file', 'max:'.ProfilePreferences::MAX_PHOTO_KILOBYTES,
                'mimetypes:image/jpeg,image/png,image/webp', 'dimensions:max_width=512,max_height=512'],
        ]);
        $context = Context::fromRequest($request);
        $conversation = $this->commands->changePhoto($context, $conversationId, $request->file('photo'));

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function removePhoto(Request $request, int $conversationId): JsonResponse
    {
        $context = Context::fromRequest($request);
        $conversation = $this->commands->changePhoto($context, $conversationId, null);

        return response()->json(['conversation' => $this->view->detail($context, $conversation)]);
    }

    public function showPhoto(Request $request, int $conversationId, string $key): Response
    {
        MessageRules::requireFeature('groups');
        [$conversation] = $this->access->get(Context::fromRequest($request), $conversationId);
        abort_unless($conversation->type === 'group', 404);
        $photo = $conversation->photo()->where('key', $key)->firstOrFail();

        return response(base64_decode($photo->photo, true), 200, ['Content-Type' => $photo->mime_type]);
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

    public function memberArchive(Request $request, int $conversationId): Response
    {
        $data = $request->validate(['archived' => ['required', 'boolean']]);
        $this->commands->archiveForMember(Context::fromRequest($request), $conversationId, (bool) $data['archived']);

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
