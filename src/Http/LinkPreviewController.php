<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ConversationAccess;
use TeamKrope\InnerThreads\Support\LinkPreviews;
use TeamKrope\InnerThreads\Support\MessageRules;
use TeamKrope\InnerThreads\Support\PublicWeb;

final class LinkPreviewController
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly LinkPreviews $previews,
    ) {}

    public function lookup(Request $request, int $conversationId): JsonResponse
    {
        $context = $this->context($request);
        $this->access->get($context, $conversationId);
        $data = $request->validate(['url' => ['required', 'string', 'max:'.PublicWeb::URL_LIMIT]]);

        return response()->json(['preview' => $this->previews->lookup($context, $conversationId, $data['url'])]);
    }

    public function draftImage(Request $request, int $conversationId, string $key): Response
    {
        $context = $this->context($request);
        $this->access->get($context, $conversationId);
        $preview = $this->previews->cached($context, $conversationId, $key);

        return $this->image($preview['image_type'] ?? null, $preview['image'] ?? null);
    }

    public function messageImage(Request $request, int $conversationId, int $messageId): Response
    {
        [, $membership] = $this->access->get($this->context($request), $conversationId);
        $message = $this->access->history($membership)->whereNull('deleted_at')->findOrFail($messageId);
        $preview = $message->linkPreview()->first(['image_type', 'image']);

        return $this->image($preview?->image_type, $preview?->image);
    }

    private function context(Request $request): Context
    {
        MessageRules::requireFeature('link_previews');

        return Context::fromRequest($request);
    }

    private function image(?string $type, ?string $encoded): Response
    {
        abort_unless($type && $encoded && ($bytes = base64_decode($encoded, true)), 404);

        return response($bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
