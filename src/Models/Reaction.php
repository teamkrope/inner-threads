<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Model;

final class Reaction extends Model
{
    public $timestamps = false;

    protected $table = 'inner_threads_reactions';

    protected $guarded = [];
}
