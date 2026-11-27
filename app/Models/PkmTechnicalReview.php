<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'item_number',
    'agency_code',
    'agency_name',
    'stance',
    'reference_no',
    'review_date',
    'is_osc_online',
    'comments',
    'sort_order',
])]
class PkmTechnicalReview extends Model
{
    use HasUlids;

    protected $table = 'perancang.app_pkm_technical_reviews';

    public function pkmApplication(): BelongsTo
    {
        return $this->belongsTo(PkmApplication::class, 'application_id', 'application_id');
    }

    public function stanceLabel(): string
    {
        return match ($this->stance) {
            'tiada_halangan' => 'Tiada halangan',
            'tidak_menyokong' => 'Tidak menyokong',
            'belum_diperolehi' => 'Ulasan belum diperolehi',
            'tidak_berkaitan' => 'Tidak berkaitan',
            default => 'Makluman / Bersyarat',
        };
    }

    public function stanceBadgeClass(): string
    {
        return match ($this->stance) {
            'tiada_halangan' => 'status-approved',
            'tidak_menyokong' => 'status-rejected',
            'belum_diperolehi' => 'status-awaiting_feedback',
            'tidak_berkaitan' => 'status-closed',
            default => 'status-in_review',
        };
    }

    protected function casts(): array
    {
        return [
            'review_date' => 'date',
            'is_osc_online' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
