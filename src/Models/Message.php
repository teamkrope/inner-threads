<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class Message extends Model
{
    protected $table = 'tkit_messages';

    protected $guarded = [];

    protected $hidden = ['body', 'encrypted'];

    protected $casts = [
        'encrypted' => 'boolean',
        'is_voice' => 'boolean',
        'voice_metadata' => 'array',
        'group_event' => 'array',
        'mention_all' => 'boolean',
        'mentions' => 'array',
        'edited_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function linkPreview(): HasOne
    {
        return $this->hasOne(LinkPreview::class);
    }

    public function attachmentLabel(): string
    {
        return __($this->is_voice ? 'inner-threads::widget.voice_message' : 'inner-threads::widget.attachment');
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
            ->from('tkit_hidden_messages')
            ->whereColumn('message_id', 'tkit_messages.id')
            ->where('actor', $actor));
    }
}
