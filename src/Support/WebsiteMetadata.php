<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use DOMDocument;

final class WebsiteMetadata
{
    public function __construct(private readonly PublicWeb $web) {}

    /** @return array{url: string, title: string, description: string, image_type: ?string, image: ?string}|null */
    public function fetch(string $url): ?array
    {
        if (! class_exists(DOMDocument::class)) {
            return null;
        }
        $deadline = microtime(true) + 2.4;
        $page = $this->web->get($url, 'text/html, application/xhtml+xml', 384 * 1024, $deadline, partial: true);
        if (! $page || ! in_array($page['type'], ['text/html', 'application/xhtml+xml'], true)) {
            return null;
        }

        $html = $page['body'];
        $headEnd = stripos($html, '</head');
        if ($headEnd !== false) {
            $html = substr($html, 0, $headEnd).'</head></html>';
        }
        // This parser never executes scripts or loads page resources.
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $meta = [];
        foreach ($document->getElementsByTagName('meta') as $node) {
            $key = strtolower($node->getAttribute('property') ?: $node->getAttribute('name'));
            $content = trim($node->getAttribute('content'));
            if ($content !== '') {
                $meta[$key] ??= $content;
            }
        }
        $title = $this->clean($meta['og:title'] ?? $meta['twitter:title'] ?? $document->getElementsByTagName('title')->item(0)?->textContent ?? '', 180);
        $description = $this->clean($meta['og:description'] ?? $meta['twitter:description'] ?? $meta['description'] ?? '', 300);
        $image = $imageType = null;
        $imageUrl = PublicWeb::resolve($page['url'], $meta['og:image:secure_url'] ?? $meta['og:image'] ?? $meta['twitter:image'] ?? '');
        if ($imageUrl !== null) {
            $thumbnail = $this->web->get($imageUrl, 'image/png, image/jpeg, image/webp, image/gif', 256 * 1024, $deadline);
            if ($thumbnail) {
                $size = @getimagesizefromstring($thumbnail['body']);
                if ($size && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= 4096 * 4096
                    && in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                    $imageType = $size['mime'];
                    $image = base64_encode($thumbnail['body']);
                }
            }
        }
        if ($title === '' && $description === '' && $image === null) {
            return null;
        }

        return ['url' => $url, 'title' => $title, 'description' => $description, 'image_type' => $imageType, 'image' => $image];
    }

    private function clean(string $value, int $limit): string
    {
        $value = preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($value, 'UTF-8')) ?? '';

        return mb_substr(trim($value), 0, $limit);
    }
}
