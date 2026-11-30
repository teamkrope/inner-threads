<?php

declare(strict_types=1);

namespace Unknown017\Messages\Models;

use Illuminate\Database\Eloquent\Model;

final class Reaction extends Model
{
    public $timestamps = false;

    protected $table = 'u017_reactions';

    protected $guarded = [];
}
