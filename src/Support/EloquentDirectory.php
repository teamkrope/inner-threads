<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use LogicException;
use TeamKrope\InnerThreads\Contracts\UserDirectory;

class EloquentDirectory implements UserDirectory
{
    public function workspace(Request $request, Authenticatable $viewer): string
    {
        return (string) config('inner-threads.users.workspace');
    }

    public function search(Context $context, string $query, int $limit): array
    {
        return $this->searchPage($context, $query, $limit, 0);
    }

    public function inboxPage(Context $context, int $limit, int $offset): array
    {
        return $this->searchPage($context, '', $limit, $offset);
    }

    public function searchPage(Context $context, string $query, int $limit, int $offset): array
    {
        $builder = $this->visibleUsers($context);
        $idColumn = $this->idColumn($builder->getModel());
        $nameColumn = config('inner-threads.users.name_column');

        if ($query !== '') {
            $name = $builder->getQuery()->getGrammar()->wrap($nameColumn);
            $term = strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $builder->whereRaw("LOWER({$name}) LIKE ? ESCAPE '!'", ["%{$term}%"]);
        }

        return $builder->where($idColumn, '!=', $context->id)
            ->orderBy($nameColumn)
            ->orderBy($idColumn)
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (Model $user): array => $this->profile($user, $idColumn))
            ->all();
    }

    public function profiles(Context $context, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $builder = $this->visibleUsers($context);
        $idColumn = $this->idColumn($builder->getModel());

        return $builder->whereIn($idColumn, $ids)
            ->get()
            ->mapWithKeys(function (Model $user) use ($idColumn): array {
                $profile = $this->profile($user, $idColumn);

                return [$profile['id'] => $profile];
            })
            ->all();
    }

    /**
     * Override this query when the host has a company, team or tenant visibility rule.
     */
    protected function visibleUsers(Context $context): Builder
    {
        $modelClass = config('inner-threads.users.model');
        $model = $modelClass ? new $modelClass : $context->viewer;
        if (! $model instanceof Model || ! $model instanceof Authenticatable) {
            throw new LogicException('Configure an Eloquent user model or implement the Inner Threads UserDirectory contract.');
        }

        $query = $model->newQuery();
        $activeColumn = config('inner-threads.users.active_column');

        return $activeColumn
            ? $query->where($activeColumn, config('inner-threads.users.active_value'))
            : $query;
    }

    private function idColumn(Model $model): string
    {
        return config('inner-threads.users.id_column') ?: $model->getAuthIdentifierName();
    }

    private function profile(Model $user, string $idColumn): array
    {
        $avatarColumn = config('inner-threads.users.avatar_column');
        $avatar = $avatarColumn ? $user->getAttribute($avatarColumn) : null;

        return [
            'id' => (string) $user->getAttribute($idColumn),
            'name' => (string) ($user->getAttribute(config('inner-threads.users.name_column')) ?: __('inner-threads::widget.unknown_user')),
            'avatar_url' => is_string($avatar) ? $avatar : null,
        ];
    }
}
