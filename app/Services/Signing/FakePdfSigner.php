<?php

declare(strict_types=1);

namespace App\Services\Signing;

use App\Contracts\PdfSigner;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;
use App\Support\Signing\SigningFailed;

/** Test and local signer: appends deterministic bytes so the fingerprint changes. Not a signature. */
final class FakePdfSigner implements PdfSigner
{
    public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
    {
        $bytes = @file_get_contents($inputPath);
        if ($bytes === false) {
            throw new SigningFailed('Input file is not readable.');
        }
        if (str_contains($bytes, '/Encrypt')) {
            throw new SigningFailed('PDF is encrypted and cannot be signed.');
        }
        if (@file_put_contents($outputPath, $bytes."\n%iNDECS-fake-signature\n") === false) {
            throw new SigningFailed('Output file could not be written.');
        }

        return new SignatureResult((string) hash_file('sha256', $outputPath), str_repeat('f', 64), 'CN=Fake', 'PAdES-B-B');
    }
}
