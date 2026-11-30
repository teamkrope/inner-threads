<?php

declare(strict_types=1);

namespace Unknown017\Messages\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Unknown017\Messages\Models\Attachment;
use Unknown017\Messages\Support\Attachments;
use Unknown017\Messages\Support\Context;
use Unknown017\Messages\Support\ConversationAccess;
use Unknown017\Messages\Support\MessageRules;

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
