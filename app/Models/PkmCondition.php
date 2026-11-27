<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'source',
    'condition_number',
    'condition_text',
])]
class PkmCondition extends Model
{
    use HasUlids;

    protected $table = 'perancang.app_pkm_conditions';

    public function pkmApplication(): BelongsTo
    {
        return $this->belongsTo(PkmApplication::class, 'application_id', 'application_id');
    }

    protected function casts(): array
    {
        return [
            'condition_number' => 'integer',
        ];
    }
}
