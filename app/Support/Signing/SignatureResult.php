<?php

declare(strict_types=1);

namespace App\Support\Signing;

final readonly class SignatureResult
{
    /** @param string $level PAdES-B-B, PAdES-B-T or PAdES-B-LT */
    public function __construct(
        public string $signedSha256,
        public string $certificateFingerprint,
        public string $certificateSubject,
        public string $level,
    ) {}
}
