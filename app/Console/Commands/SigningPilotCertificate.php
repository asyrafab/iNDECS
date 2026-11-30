<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** KEJ-001 Phase 1: a self-signed pilot certificate for the iNDECS signer. Never stored in the repository. */
final class SigningPilotCertificate extends Command
{
    protected $signature = 'signing:pilot-certificate {--path= : Where to write the PKCS#12 file} {--days=730} {--force}';

    protected $description = 'Create the self-signed MBSP iNDECS (Perintis) signing certificate as a PKCS#12 file';

    public function handle(): int
    {
        $path = (string) ($this->option('path') ?: config('signing.pkcs12.path'));
        $passphrase = (string) config('signing.pkcs12.passphrase');
        $days = max(1, (int) $this->option('days'));

        if ($passphrase === '') {
            $this->error('Set SIGNING_PKCS12_PASSPHRASE in .env first.');

            return self::FAILURE;
        }
        if (! $this->allowedPath($path)) {
            $this->error('The certificate must be outside the repository, or under storage/app/signing/.');

            return self::FAILURE;
        }
        if (is_file($path) && ! $this->option('force')) {
            $this->error('A file already exists at that path. Use --force to replace it.');

            return self::FAILURE;
        }

        $config = tempnam(sys_get_temp_dir(), 'indecs-ossl');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[v3_sign]\nbasicConstraints=critical,CA:FALSE\n"
            ."keyUsage=critical,digitalSignature,nonRepudiation\nsubjectKeyIdentifier=hash\n");
        try {
            $options = ['config' => $config, 'private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'digest_alg' => 'sha256', 'x509_extensions' => 'v3_sign'];
            $key = openssl_pkey_new($options);
            $csr = $key ? openssl_csr_new(['commonName' => 'MBSP iNDECS (Perintis)', 'organizationName' => 'Majlis Bandaraya Seberang Perai',
                'countryName' => 'MY'], $key, $options) : false;
            $cert = $csr ? openssl_csr_sign($csr, null, $key, $days, $options, random_int(1, PHP_INT_MAX)) : false;
            if (! $cert || ! openssl_pkcs12_export($cert, $pkcs12, $key, $passphrase, ['friendly_name' => 'MBSP iNDECS (Perintis)'])) {
                $this->error('OpenSSL could not create the certificate: '.(string) openssl_error_string());

                return self::FAILURE;
            }
        } finally {
            @unlink($config);
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $pkcs12);
        $this->info('Pilot certificate written to '.$path.' (valid '.$days.' days).');
        $this->line('Fingerprint (SHA-256): '.openssl_x509_fingerprint($cert, 'sha256'));

        return self::SUCCESS;
    }

    private function allowedPath(string $path): bool
    {
        $normalise = fn (string $p): string => strtolower(rtrim(str_replace('\\', '/', $p), '/'));
        $target = $normalise($path);

        return ! Str::startsWith($target, $normalise(base_path()).'/')
            || Str::startsWith($target, $normalise(storage_path('app/signing')).'/');
    }
}
