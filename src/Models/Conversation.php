<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Conversation extends Model
{
    protected $table = 'inner_threads_conversations';

    protected $guarded = [];

    protected $casts = [
        'archived_at' => 'datetime',
        'last_message_id' => 'integer',
    ];

    public function members(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
