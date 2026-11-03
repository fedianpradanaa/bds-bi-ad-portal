<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'timestamp',
    'thread_source',
    'log_level',
    'component_modul',
    'message_detail',
    'master_id',
])]
class BriquettingOperationLog extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'timestamp' => 'datetime',
        ];
    }

    public function master(): BelongsTo
    {
        return $this->belongsTo(BriquettingOperationLogMaster::class, 'master_id');
    }
}
