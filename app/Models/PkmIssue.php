<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'issue_category',
    'subject_or_agency',
    'description',
    'charge_amount',
    'developer_response',
    'department_remarks',
    'sort_order',
])]
class PkmIssue extends Model
{
    use HasUlids;

    protected $table = 'perancang.app_pkm_issues';

    public function pkmApplication(): BelongsTo
    {
        return $this->belongsTo(PkmApplication::class, 'application_id', 'application_id');
    }

    public function categoryLabel(): string
    {
        return match ($this->issue_category) {
            'technical_agency' => 'Isu Jabatan Teknikal',
            'non_compliance' => 'Perkara Tidak Dipatuhi',
            'rezoning' => 'Perlingkungan Semula',
            'objection_hearing' => 'Pendengaran Bantahan',
            'developer_appeal' => 'Rayuan Pemaju',
            default => 'Isu Perancangan',
        };
    }

    protected function casts(): array
    {
        return [
            'charge_amount' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }
}
