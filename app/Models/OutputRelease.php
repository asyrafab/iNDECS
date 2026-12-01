<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PRC-001 Part 2: the other party may download this issued letter and its signed plans. Final; never undone. */
final class OutputRelease extends Model
{
    protected $table = 'core.output_releases';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['released_at' => 'datetime'];
    }

    public function letter(): BelongsTo
    {
        return $this->belongsTo(IssuedLetter::class, 'issued_letter_id');
    }
}
