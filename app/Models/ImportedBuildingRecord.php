<?php

declare(strict_types=1);

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Immutable provenance retained beside the merged departmental record. */
final class ImportedBuildingRecord extends Model
{
    protected $table = 'bangunan.app_pb_legacy_records';

    protected $primaryKey = 'application_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        self::saving(fn () => throw new DomainException('Sumber warisan yang digabung adalah baca sahaja.'));
        self::deleting(fn () => throw new DomainException('Sumber warisan yang digabung adalah baca sahaja.'));
    }

    protected function casts(): array
    {
        return ['source_payload' => 'array', 'consultants_payload' => 'array', 'buildings_payload' => 'array', 'review_notes' => 'array'];
    }

    public function ccc(): HasMany
    {
        return $this->hasMany(ImportedBuildingCcc::class, 'file_reference', 'file_reference')->orderBy('legacy_ccc_id');
    }
}
