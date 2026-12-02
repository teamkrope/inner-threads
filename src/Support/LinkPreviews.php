<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Support\Facades\Cache;
use TeamKrope\InnerThreads\Models\LinkPreview;
use TeamKrope\InnerThreads\Models\Message;

final class LinkPreviews
{
    public function __construct(
        private readonly WebsiteMetadata $website,
        private readonly BodyCipher $cipher,
    ) {}

    public function lookup(Context $context, int $conversation, string $url): ?array
    {
        $key = hash('sha256', $url);
        $payload = Cache::remember($this->cacheKey($context, $conversation, $key), 600, function () use ($url) {
            $website = $this->website->fetch($url);

            return $website ? $this->cipher->store(json_encode($website, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) : false;
        });
        $preview = $payload ? $this->metadata(new LinkPreview($payload)) : null;
        if (! $preview) {
            return null;
        }

        return [
            'url' => $preview['url'],
            'title' => $preview['title'],
            'description' => $preview['description'],
            'image_url' => $preview['image_type']
                ? route('inner-threads.link-preview.draft-image', ['conversationId' => $conversation, 'key' => $key], false)
                : null,
        ];
    }

    public function cached(Context $context, int $conversation, string $key): ?array
    {
        $payload = Cache::get($this->cacheKey($context, $conversation, $key));

        return $payload ? $this->metadata(new LinkPreview($payload)) : null;
    }

    public function save(Context $context, Message $message, array $data, bool $editing = false): void
    {
        $enabled = MessageRules::enabled('link_previews');
        if (! $editing && (! $enabled || ! isset($data['link_preview_url']))) {
            return;
        }

        $existing = $editing ? $message->linkPreview()->first(['message_id', 'body', 'encrypted']) : null;
        $existingUrl = $existing ? $this->metadata($existing)['url'] : null;
        $url = array_key_exists('link_preview_url', $data) ? $data['link_preview_url'] : $existingUrl;
        if ($url && $this->contains($data['text'] ?? '', $url)) {
            if ($url === $existingUrl) {
                return;
            }
            $preview = $enabled ? rescue(
                fn () => $this->cached($context, (int) $message->conversation_id, hash('sha256', $url)),
                null,
                report: false,
            ) : null;
            if ($preview && $preview['url'] === $url) {
                $message->linkPreview()->updateOrCreate([], [
                    ...$this->cipher->store(json_encode([
                        'url' => $url, 'title' => $preview['title'], 'description' => $preview['description'],
                    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
                    'image_type' => $preview['image_type'],
                    'image' => $preview['image'],
                ]);

                return;
            }
        }

        $existing?->delete();
    }

    public function view(Message $message): ?array
    {
        $preview = $message->linkPreview;
        if (! $preview) {
            return null;
        }

        return [
            ...$this->metadata($preview),
            'image_url' => $preview->image_type ? route('inner-threads.link-preview.message-image', [
                'conversationId' => $message->conversation_id, 'messageId' => $message->id,
            ], false) : null,
        ];
    }

    private function metadata(LinkPreview $preview): array
    {
        return json_decode($this->cipher->read($preview), true, flags: JSON_THROW_ON_ERROR);
    }

    private function cacheKey(Context $context, int $conversation, string $key): string
    {
        return 'inner-threads:link-preview:v1:'.hash('sha256', $context->workspace.':'.$context->actor.':'.$conversation.':'.$key);
    }

    private function contains(string $text, string $url): bool
    {
        preg_match_all('~https?://[^\s<>"\']+~iu', $text, $matches);
        foreach ($matches[0] as $match) {
            $match = rtrim($match, '.,!?;:');
            while (str_ends_with($match, ')') && substr_count($match, ')') > substr_count($match, '(')) {
                $match = substr($match, 0, -1);
            }
            if ($match === $url) {
                return true;
            }
        }

        return false;
    }
}
