<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** KEJ-001: one file covered by an issued letter (the letter itself, a signed approved plan, or a listed file). */
final class SignedDocument extends Model
{
    protected $table = 'core.signed_documents';

    public $timestamps = false;

    protected $guarded = ['*'];

    public const NOT_SIGNED_LABELS = [
        'encrypted' => 'Tidak ditandatangani — fail PDF berkunci kata laluan.',
        'not_pdf' => 'Tidak ditandatangani — bukan fail PDF. Disahkan melalui cap jari fail sahaja.',
        'not_checklist' => 'Tidak ditandatangani — dokumen sokongan atau dokumen pihak lain.',
    ];

    protected function casts(): array
    {
        return ['byte_size' => 'integer', 'created_at' => 'datetime'];
    }

    public function letter(): BelongsTo
    {
        return $this->belongsTo(IssuedLetter::class, 'issued_letter_id');
    }
}
