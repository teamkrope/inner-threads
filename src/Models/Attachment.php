<?php

declare(strict_types=1);

namespace Unknown017\Messages\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Attachment extends Model
{
    public $timestamps = false;

    protected $table = 'u017_attachments';

    protected $guarded = [];

    protected $hidden = ['disk', 'path'];

    protected $casts = ['bytes' => 'integer'];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
