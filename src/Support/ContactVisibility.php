<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use LogicException;
use TeamKrope\InnerThreads\Contracts\ContactRoleResolver;
use TeamKrope\InnerThreads\Contracts\PagedUserDirectory;
use TeamKrope\InnerThreads\Contracts\UserDirectory;

final class ContactVisibility
{
    private const BATCH_SIZE = 100;
    private const SEARCH_SCAN_LIMIT = 1000;

    public function __construct(private readonly UserDirectory $directory) {}

    public static function enabled(): bool
    {
        return (bool) config('inner-threads.visibility.enabled');
    }

    public function search(Context $context, string $query, int $limit): array
    {
        if (! self::enabled()) {
            return $this->directory->search($context, $query, $limit);
        }

        $allows = $this->filterFor($context);
        if ($allows === null) {
            return [];
        }

        $directory = $this->pagedDirectory();
        if ($directory === null) {
            return array_values($allows($this->directory->search($context, $query, $limit)));
        }

        // The underlying limit is a candidate limit. Continue past filtered rows.
        $people = [];
        for ($offset = 0; $offset < self::SEARCH_SCAN_LIMIT; $offset += self::BATCH_SIZE) {
            $batch = $directory->searchPage($context, $query, self::BATCH_SIZE, $offset);
            $people = array_merge($people, array_values($allows($batch)));
            if (count($people) >= $limit || count($batch) < self::BATCH_SIZE) {
                break;
            }
        }

        return array_slice($people, 0, $limit);
    }

    /** @return array{list<array>, ?int} */
    public function inboxPage(Context $context, int $page, int $limit): array
    {
        $directory = $this->pagedDirectory();
        if ($directory === null) {
            return [$page === 1 ? $this->search($context, '', $limit) : [], null];
        }

        $enabled = self::enabled();
        $allows = $enabled ? $this->filterFor($context) : null;
        if ($enabled && $allows === null) {
            return [[], null];
        }

        $batch = $directory->searchPage($context, '', $limit + 1, ($page - 1) * $limit);
        $next = $page < 1000000 && count($batch) > $limit ? $page + 1 : null;
        $people = array_slice($batch, 0, $limit);

        return [$allows === null ? $people : array_values($allows($people)), $next];
    }

    /** @param list<string> $ids */
    public function profiles(Context $context, array $ids): array
    {
        return $ids === [] ? [] : $this->filterProfiles($context, $this->directory->profiles($context, $ids));
    }

    public function filterProfiles(Context $context, array $profiles): array
    {
        if (! self::enabled() || $profiles === []) {
            return $profiles;
        }

        $allows = $this->filterFor($context);

        return $allows === null ? [] : $allows($profiles);
    }

    private function pagedDirectory(): EloquentDirectory|PagedUserDirectory|null
    {
        // A custom directory may override search with tighter access rules.
        return $this->directory::class === EloquentDirectory::class || $this->directory instanceof PagedUserDirectory
            ? $this->directory : null;
    }

    /** @return (\Closure(array): array)|null */
    private function filterFor(Context $context): ?\Closure
    {
        $class = config('inner-threads.visibility.role_resolver');
        if (! is_string($class) || ! is_a($class, ContactRoleResolver::class, true)) {
            throw new LogicException('Set inner-threads.visibility.role_resolver to a class implementing ContactRoleResolver.');
        }
        $resolver = app($class);
        $rules = config('inner-threads.visibility.rules');
        $viewerRoles = $resolver->roles($context, [$context->id])[$context->id] ?? [];
        $allowed = [];
        $hasRule = false;
        foreach ($viewerRoles as $role) {
            if (isset($rules[$role])) {
                $hasRule = true;
                $allowed = array_merge($allowed, $rules[$role]);
            }
        }
        if (! $hasRule) {
            return null;
        }

        $shared = config('inner-threads.visibility.shared_contacts')[$context->workspaceKey] ?? [];
        if (in_array('*', $allowed, true)) {
            return static fn (array $people): array => $people;
        }

        $shared = array_fill_keys($shared, true);
        $allowed = array_fill_keys($allowed, true);

        return static function (array $people) use ($context, $resolver, $shared, $allowed): array {
            $candidates = array_map(static fn (array $person): string => (string) $person['id'], $people);
            $ids = array_values(array_filter($candidates, static fn (string $id): bool => ! isset($shared[$id])));
            $roles = $ids === [] || $allowed === [] ? [] : $resolver->roles($context, $ids);

            return array_filter($people, static function (array $person) use ($roles, $shared, $allowed): bool {
                $id = (string) $person['id'];

                return isset($shared[$id]) || array_intersect_key($allowed, array_fill_keys($roles[$id] ?? [], true)) !== [];
            });
        };
    }
}
