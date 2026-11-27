<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'lot_number',
    'notice_date',
    'has_objection',
    'objection_status_text',
    'objector_name',
    'objection_letter_date',
    'objection_reasons',
    'sort_order',
])]
class PkmNeighbourNotice extends Model
{
    use HasUlids;

    protected $table = 'perancang.app_pkm_neighbour_notices';

    public function pkmApplication(): BelongsTo
    {
        return $this->belongsTo(PkmApplication::class, 'application_id', 'application_id');
    }

    protected function casts(): array
    {
        return [
            'notice_date' => 'date',
            'has_objection' => 'boolean',
            'objection_letter_date' => 'date',
            'sort_order' => 'integer',
        ];
    }
}
