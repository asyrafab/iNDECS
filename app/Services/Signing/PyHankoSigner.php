<?php

declare(strict_types=1);

namespace App\Services\Signing;

use App\Contracts\PdfSigner;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;
use App\Support\Signing\SigningFailed;
use Symfony\Component\Process\Process;
use Throwable;

/** Runs tools/signer/sign.py (pyHanko) in isolated mode. The secret is passed by environment only. */
final class PyHankoSigner implements PdfSigner
{
    public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
    {
        $command = [(string) config('signing.python'), '-I', (string) config('signing.script'), 'sign',
            '--in', $inputPath, '--out', $outputPath, '--field', $request->fieldName,
            '--reason', $request->reason, '--location', $request->location];
        if (filled(config('signing.pkcs11.module'))) {
            array_push($command, '--pkcs11-module', (string) config('signing.pkcs11.module'),
                '--token-label', (string) config('signing.pkcs11.token_label'), '--key-label', (string) config('signing.pkcs11.key_label'));
        } else {
            array_push($command, '--pkcs12', (string) config('signing.pkcs12.path'));
        }
        if (filled(config('signing.tsa_url'))) {
            array_push($command, '--tsa-url', (string) config('signing.tsa_url'));
            if (config('signing.with_ltv')) {
                $command[] = '--ltv';
            }
        }

        $process = new Process($command, null, ['SIGNING_SECRET' => (string) (config('signing.pkcs11.module')
            ? config('signing.pkcs11.pin') : config('signing.pkcs12.passphrase'))]);
        $process->setTimeout((float) config('signing.timeout', 120));
        try {
            $process->run();
        } catch (Throwable $e) {
            throw new SigningFailed('Signer could not run: '.$e->getMessage(), 0, $e);
        }

        $output = json_decode(trim($process->getOutput()), true);
        if (! $process->isSuccessful() || ! is_array($output) || isset($output['error'])) {
            $message = is_array($output) && isset($output['error']) ? (string) $output['error'] : trim($process->getErrorOutput());
            throw new SigningFailed($message !== '' ? $message : 'Signer failed with exit code '.$process->getExitCode());
        }
        $actual = is_file($outputPath) ? hash_file('sha256', $outputPath) : false;
        if ($actual === false || ! hash_equals((string) ($output['signed_sha256'] ?? ''), $actual)) {
            throw new SigningFailed('Signed file fingerprint does not match the signer report.');
        }

        return new SignatureResult($actual, (string) $output['cert_sha256'], (string) $output['subject'], (string) $output['level']);
    }
}
