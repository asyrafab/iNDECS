<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** KEJ-001: an official, signed decision letter. Content is frozen at reservation; only state and status change. */
final class IssuedLetter extends Model
{
    use HasUlids;

    protected $table = 'core.issued_letters';

    protected $guarded = ['*'];

    public const STATUS_LABELS = ['active' => 'Aktif', 'superseded' => 'Digantikan', 'revoked' => 'Dibatalkan'];

    protected function casts(): array
    {
        return ['content_snapshot' => 'array', 'template_version' => 'integer', 'attempts' => 'integer', 'byte_size' => 'integer',
            'issued_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(ApplicationDecision::class, 'decision_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SignedDocument::class, 'issued_letter_id');
    }

    public function isIssued(): bool
    {
        return $this->state === 'issued';
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
