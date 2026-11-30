<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;

/** Adds an invisible PAdES signature as an incremental update. Throws SigningFailed on any failure. */
interface PdfSigner
{
    public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult;
}
