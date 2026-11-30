<?php

declare(strict_types=1);

namespace Unknown017\Messages\Models;

use Illuminate\Database\Eloquent\Model;

final class Membership extends Model
{
    protected $table = 'u017_memberships';

    protected $guarded = [];

    protected $casts = [
        'visible_after' => 'integer',
        'joined_after' => 'integer',
        'delivered_through' => 'integer',
        'read_through' => 'integer',
        'muted' => 'boolean',
    ];

    public function canManage(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true);
    }
}
