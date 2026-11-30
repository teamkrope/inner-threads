<?php

declare(strict_types=1);

namespace Unknown017\Messages\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use LogicException;
use Unknown017\Messages\Contracts\UserDirectory;

class EloquentDirectory implements UserDirectory
{
    public function workspace(Request $request, Authenticatable $viewer): string
    {
        return (string) config('unknown017-messages.users.workspace');
    }

    public function search(Context $context, string $query, int $limit): array
    {
        $builder = $this->visibleUsers($context);
        $idColumn = $this->idColumn($builder->getModel());
        $nameColumn = config('unknown017-messages.users.name_column');

        if ($query !== '') {
            $name = $builder->getQuery()->getGrammar()->wrap($nameColumn);
            $term = strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $builder->whereRaw("LOWER({$name}) LIKE ? ESCAPE '!'", ["%{$term}%"]);
        }

        return $builder->where($idColumn, '!=', $context->id)
            ->orderBy($nameColumn)
            ->orderBy($idColumn)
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
        $modelClass = config('unknown017-messages.users.model');
        $model = $modelClass ? new $modelClass : $context->viewer;
        if (! $model instanceof Model || ! $model instanceof Authenticatable) {
            throw new LogicException('Configure an Eloquent user model or implement the Messages UserDirectory contract.');
        }

        $query = $model->newQuery();
        $activeColumn = config('unknown017-messages.users.active_column');

        return $activeColumn
            ? $query->where($activeColumn, config('unknown017-messages.users.active_value'))
            : $query;
    }

    private function idColumn(Model $model): string
    {
        return config('unknown017-messages.users.id_column') ?: $model->getAuthIdentifierName();
    }

    private function profile(Model $user, string $idColumn): array
    {
        $avatarColumn = config('unknown017-messages.users.avatar_column');
        $avatar = $avatarColumn ? $user->getAttribute($avatarColumn) : null;

        return [
            'id' => (string) $user->getAttribute($idColumn),
            'name' => (string) ($user->getAttribute(config('unknown017-messages.users.name_column')) ?: __('unknown017-messages::widget.unknown_user')),
            'avatar_url' => is_string($avatar) ? $avatar : null,
        ];
    }
}
