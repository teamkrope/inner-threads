<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use TeamKrope\InnerThreads\Support\Context;
use TeamKrope\InnerThreads\Support\ProfilePreferences;

final class ProfileController
{
    public function __construct(private readonly ProfilePreferences $preferences) {}

    public function update(Request $request): JsonResponse
    {
        $changes = $request->validate([
            'theme' => ['sometimes', 'required', Rule::in(['light', 'dark'])],
            'notifications_muted' => ['sometimes', 'required', 'boolean'],
        ]);
        $context = Context::fromRequest($request);
        if ($changes !== []) {
            $this->preferences->update($context, $changes);
        }

        return response()->json($this->preferences->current($context));
    }

    public function storePhoto(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'file', 'max:'.ProfilePreferences::MAX_PHOTO_KILOBYTES,
                'mimetypes:image/jpeg,image/png,image/webp', 'dimensions:max_width=512,max_height=512'],
        ]);
        $context = Context::fromRequest($request);
        $photo = $request->file('photo');
        $this->preferences->update($context, [
            'photo_key' => (string) Str::uuid(),
            'photo_type' => $photo->getMimeType(),
            'photo' => base64_encode($photo->get()),
        ]);

        return response()->json($this->preferences->current($context));
    }

    public function destroyPhoto(Request $request): JsonResponse
    {
        $context = Context::fromRequest($request);
        $this->preferences->update($context, ['photo_key' => null, 'photo_type' => null, 'photo' => null]);

        return response()->json($this->preferences->current($context));
    }

    public function showPhoto(Request $request, string $key): Response
    {
        $photo = $this->preferences->photo(Context::fromRequest($request), $key);

        return response(base64_decode($photo->photo, true), 200, ['Content-Type' => $photo->photo_type]);
    }
}
