<?php

declare(strict_types=1);

namespace App\Services\Perancang\BorangJ;

use Carbon\CarbonImmutable;

/** Borang J: the applicant has 115 days from the meeting that imposed the conditions. */
final class FollowupDeadline
{
    public const DAYS = 115;

    public static function from(string $meetingDate): string
    {
        return CarbonImmutable::parse($meetingDate, 'Asia/Kuala_Lumpur')->addDays(self::DAYS)->toDateString();
    }
}
