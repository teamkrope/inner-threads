<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Models;

use Illuminate\Database\Eloquent\Model;

final class ReceiptEvent extends Model
{
    protected $table = 'tkit_receipt_events';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['recorded_at' => 'datetime'];
}
