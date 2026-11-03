<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'mapping_value',
    'code',
    'category',
    'description',
    'recommended_action',
])]
class BriquettingOperationLogMaster extends Model
{
    public function logs(): HasMany
    {
        return $this->hasMany(BriquettingOperationLog::class, 'master_id');
    }
}
