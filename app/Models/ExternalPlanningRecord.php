<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Workshop PRC-006: a planning record that did not go through MBSP; never an application. */
#[Fillable([
    'kind',
    'reference',
    'title',
    'issuing_body',
    'decision_date',
    'location',
    'mukim',
    'notes',
    'letter_path',
    'letter_original_name',
    'letter_checksum_sha256',
    'created_by',
])]
class ExternalPlanningRecord extends Model
{
    use HasUlids;

    public const KINDS = [
        'rundingan_20a' => 'Rundingan Seksyen 20A',
        'pengecualian_pkm' => 'Pengecualian Kebenaran Merancang',
    ];

    protected $table = 'perancang.external_planning_records';

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    protected function casts(): array
    {
        return ['decision_date' => 'date'];
    }
}
