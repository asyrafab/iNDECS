<?php

declare(strict_types=1);

namespace App\Enums\Osc;

enum NadiOutcome: string
{
    case Approved = 'approved';
    case Conditional = 'approved_with_conditions';
    case Rejected = 'rejected';
    case Deferred = 'deferred';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'Diluluskan',
            self::Conditional => 'Diluluskan dengan Syarat',
            self::Rejected => 'Tolak',
            self::Deferred => 'Tangguh',
        };
    }
}
