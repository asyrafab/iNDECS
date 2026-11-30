<?php

declare(strict_types=1);

namespace App\Services\Signing;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** KEJ-001: official letter references from a yearly counter. Call inside the issuing transaction. */
final class LetterReferenceSequence
{
    public function next(string $scope, CarbonInterface $at): string
    {
        $pattern = config('signing.reference_patterns.'.$scope);
        if (! is_string($pattern) || $pattern === '') {
            throw new RuntimeException("No reference pattern for {$scope}.");
        }
        $year = (int) $at->format('Y');
        $number = (int) DB::selectOne('INSERT INTO core.letter_sequences (scope, year, last_number) VALUES (?, ?, 1)
            ON CONFLICT (scope, year) DO UPDATE SET last_number = core.letter_sequences.last_number + 1 RETURNING last_number',
            [$scope, $year])->last_number;

        return strtr($pattern, ['{YYYY}' => (string) $year, '{NNNNN}' => str_pad((string) $number, 5, '0', STR_PAD_LEFT)]);
    }
}
