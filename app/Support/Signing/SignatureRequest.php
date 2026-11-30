<?php

declare(strict_types=1);

namespace App\Support\Signing;

final readonly class SignatureRequest
{
    public function __construct(
        public string $reason,
        public string $location,
        public string $fieldName = 'iNDECS-MBSP',
    ) {}
}
