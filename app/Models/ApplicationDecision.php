<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** KEJ-001: an approver's confirm or return of one recommendation revision. Immutable once written. */
final class ApplicationDecision extends Model
{
    use HasUlids;

    protected $table = 'core.application_decisions';

    public $timestamps = false;

    protected $guarded = ['*'];

    public const OUTCOME_LABELS = ['approve' => 'Lulus', 'amend' => 'Perlu pindaan', 'reject' => 'Tolak'];

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('Keputusan tidak boleh diubah.'));
        self::deleting(fn () => throw new LogicException('Keputusan tidak boleh dipadam.'));
    }

    protected function casts(): array
    {
        return ['particulars' => 'array', 'recommendation_revision' => 'integer', 'decided_at' => 'datetime'];
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(ApplicationRecommendation::class, 'recommendation_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function isConfirmed(): bool
    {
        return $this->kind === 'confirmed';
    }

    public function outcomeLabel(): string
    {
        return self::OUTCOME_LABELS[$this->outcome] ?? $this->outcome;
    }
}
