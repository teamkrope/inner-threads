<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class Message extends Model
{
    protected $table = 'inner_threads_messages';

    protected $guarded = [];

    protected $hidden = ['body', 'encrypted'];

    protected $casts = [
        'encrypted' => 'boolean',
        'mentions' => 'array',
        'edited_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(Reaction::class);
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function scopeNotHiddenFor(Builder $query, string $actor): Builder
    {
        return $query->whereNotExists(fn (QueryBuilder $hidden) => $hidden
            ->from('inner_threads_hidden_messages')
            ->whereColumn('message_id', 'inner_threads_messages.id')
            ->where('actor', $actor));
    }
}
