<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\StaffRecord;

interface StaffDirectory
{
    /**
     * Looks up one staff member by MBSP staff number. Returns null when the number is unknown.
     *
     * @throws \RuntimeException when the directory is not configured or cannot be reached
     */
    public function find(string $staffNumber): ?StaffRecord;
}
