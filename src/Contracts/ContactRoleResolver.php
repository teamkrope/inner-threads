<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Contracts;

use TeamKrope\InnerThreads\Support\Context;

interface ContactRoleResolver
{
    /**
     * Resolve the supplied users' existing roles in the host's authorized workspace.
     *
     * @param list<string> $userIds May include the signed-in user.
     * @return array<string, list<string>> Role keys by user ID. Omit unknown users.
     */
    public function roles(Context $context, array $userIds): array;
}
