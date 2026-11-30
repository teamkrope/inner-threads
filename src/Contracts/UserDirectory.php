<?php

declare(strict_types=1);

namespace Unknown017\Messages\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Unknown017\Messages\Support\Context;

interface UserDirectory
{
    public function workspace(Request $request, Authenticatable $viewer): string;

    /**
     * Return only people the viewer may start a conversation with or add to a group.
     *
     * @return list<array{id: string, name: string, avatar_url: ?string}>
     */
    public function search(Context $context, string $query, int $limit): array;

    /**
     * Apply the same rules as search. Omit IDs the viewer is not allowed to contact.
     *
     * @param list<string> $ids
     * @return array<string, array{id: string, name: string, avatar_url: ?string}>
     */
    public function profiles(Context $context, array $ids): array;
}
