<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * One staff member from the MBSP staff directory. IC numbers are deliberately not carried:
 * iNDECS never stores, flashes, logs or shows them.
 */
final readonly class StaffRecord
{
    public function __construct(
        public string $staffNumber,
        public string $name,
        public string $post,
        public string $departmentCode,
        public string $departmentName,
        public string $statusCode,
        public string $statusName,
        public ?CarbonImmutable $endDate,
        public string $email,
        public bool $endDateUnreadable = false,
    ) {}

    /** AKTIF in MBSP and no end of service date already passed (Kuala Lumpur date). */
    public function isServing(): bool
    {
        // The description is authoritative; the code is used only when MBSP gives no description.
        $active = $this->statusName !== '' ? strtoupper($this->statusName) === 'AKTIF' : $this->statusCode === '1';
        if (! $active || $this->endDateUnreadable) {
            return false;
        }

        return $this->endDate === null || $this->endDate->greaterThanOrEqualTo(CarbonImmutable::now('Asia/Kuala_Lumpur')->startOfDay());
    }
}
