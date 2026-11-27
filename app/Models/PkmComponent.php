<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'phase',
    'block_or_type',
    'name',
    'category',
    'number_of_units',
    'number_of_storeys',
    'unit_floor_area_sqft',
    'unit_floor_area_sqm',
    'total_floor_area_sqft',
    'floor_area',
    'percentage',
    'notes',
    'sort_order',
])]
class PkmComponent extends Model
{
    use HasUlids;

    protected $table = 'perancang.app_pkm_components';

    public function pkmApplication(): BelongsTo
    {
        return $this->belongsTo(PkmApplication::class, 'application_id', 'application_id');
    }

    protected function casts(): array
    {
        return [
            'number_of_units' => 'integer',
            'number_of_storeys' => 'integer',
            'unit_floor_area_sqft' => 'decimal:2',
            'unit_floor_area_sqm' => 'decimal:2',
            'total_floor_area_sqft' => 'decimal:2',
            'floor_area' => 'decimal:2',
            'percentage' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }
}
