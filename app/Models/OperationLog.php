<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'timestamp',
    'thread_source',
    'log_level',
    'component_modul',
    'message_detail',
])]
class OperationLog extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'timestamp' => 'datetime',
        ];
    }
}
