<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TeamKrope\InnerThreads\Models\Attachment;
use TeamKrope\InnerThreads\Support\Attachments;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ConversationAccess;
use TeamKrope\InnerThreads\Support\MessageRules;

final class AttachmentController
{
    public function __construct(
        private readonly ConversationAccess $access,
        private readonly Attachments $attachments,
    ) {}

    public function download(Request $request, int $attachmentId): StreamedResponse
    {
        return $this->serve($request, $attachmentId, false);
    }

    public function preview(Request $request, int $attachmentId): StreamedResponse
    {
        return $this->serve($request, $attachmentId, true);
    }

    private function serve(Request $request, int $attachmentId, bool $preview): StreamedResponse
    {
        MessageRules::requireFeature('attachments');
        $context = Context::fromRequest($request);
        $attachment = Attachment::query()->with('message:id,conversation_id')->findOrFail($attachmentId);
        [, $own] = $this->access->get($context, $attachment->message->conversation_id);
        $this->access->history($own)->whereNull('deleted_at')->findOrFail($attachment->message_id);

        return $this->attachments->response($attachment, $preview);
    }
}
