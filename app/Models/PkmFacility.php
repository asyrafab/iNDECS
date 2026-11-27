<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'phase',
    'facility_type',
    'name',
    'units_required',
    'units_provided',
    'units_surplus',
    'area_text',
    'area_sqm',
    'percentage',
    'notes',
    'sort_order',
])]
class PkmFacility extends Model
{
    use HasUlids;

    protected $table = 'perancang.app_pkm_facilities';

    public function pkmApplication(): BelongsTo
    {
        return $this->belongsTo(PkmApplication::class, 'application_id', 'application_id');
    }

    protected function casts(): array
    {
        return [
            'units_required' => 'integer',
            'units_provided' => 'integer',
            'units_surplus' => 'integer',
            'area_sqm' => 'decimal:2',
            'percentage' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }
}
