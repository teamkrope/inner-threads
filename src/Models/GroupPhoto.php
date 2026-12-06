<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Model;

final class GroupPhoto extends Model
{
    protected $table = 'tkit_group_photos';

    protected $primaryKey = 'conversation_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['photo'];

    public function url(): string
    {
        return route('inner-threads.conversations.photo.show', ['conversationId' => $this->conversation_id, 'key' => $this->key], false);
    }
}
