<?php

declare(strict_types=1);

namespace App\Models\Osc;

use App\Enums\Osc\NadiOutcome;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ApplicationDecisionReceipt extends Model
{
    protected $table = 'core.osc_application_decision_receipts';

    protected $primaryKey = 'decision_id';

    protected $keyType = 'string';

    protected $guarded = ['*'];

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('Keputusan OSC tidak boleh diubah.'));
        self::deleting(fn () => throw new LogicException('Keputusan OSC tidak boleh dipadam.'));
    }

    protected function casts(): array
    {
        return ['outcome' => NadiOutcome::class, 'confirmed_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime'];
    }
}
