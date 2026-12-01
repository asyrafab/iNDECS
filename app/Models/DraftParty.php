<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PRC-001 Part 2: the company assigned to a draft by the registering company. One invited-or-active row per draft. */
final class DraftParty extends Model
{
    public const LIVE = ['invited', 'active'];

    public const STATUS_LABELS = ['invited' => 'Dijemput', 'active' => 'Aktif', 'declined' => 'Ditolak', 'withdrawn' => 'Ditarik balik'];

    protected $table = 'core.draft_parties';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(ApplicantDraft::class, 'draft_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
