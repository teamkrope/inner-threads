<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Contracts;

use TeamKrope\InnerThreads\Support\Context;

interface PagedUserDirectory extends UserDirectory
{
    /**
     * Return the same authorized, stably ordered candidates as search, starting at an offset.
     *
     * @return list<array{id: string, name: string, avatar_url: ?string}>
     */
    public function searchPage(Context $context, string $query, int $limit, int $offset): array;
}
