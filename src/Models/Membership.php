<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Model;

final class Membership extends Model
{
    protected $table = 'tkit_memberships';

    protected $guarded = [];

    protected $casts = [
        'visible_after' => 'integer',
        'joined_after' => 'integer',
        'delivered_through' => 'integer',
        'read_through' => 'integer',
        'notification_suppressed_through' => 'integer',
        'muted' => 'boolean',
        'archived' => 'boolean',
    ];

    public function canManage(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true);
    }
}
