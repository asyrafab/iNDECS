<?php

declare(strict_types=1);

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

/** File-level archive; a shared file reference is never treated as a unique application parent. */
final class ImportedBuildingCcc extends Model
{
    protected $table = 'bangunan.app_pb_legacy_ccc';

    protected $primaryKey = 'legacy_ccc_id';

    public $incrementing = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        self::saving(fn () => throw new DomainException('Sumber CCC warisan adalah baca sahaja.'));
        self::deleting(fn () => throw new DomainException('Sumber CCC warisan adalah baca sahaja.'));
    }

    protected function casts(): array
    {
        return ['source_payload' => 'array'];
    }
}
