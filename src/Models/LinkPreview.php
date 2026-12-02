<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Model;

final class LinkPreview extends Model
{
    protected $table = 'tkit_link_previews';

    protected $primaryKey = 'message_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['body', 'encrypted', 'image'];

    protected $casts = ['encrypted' => 'boolean'];
}
