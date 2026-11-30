<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\SigningCertificateExpiring;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** KEJ-001: warns system administrators 90, 60 and 30 days before the signing certificate expires (once each). */
final class CheckSigningCertificate extends Command
{
    public const THRESHOLDS = [30, 60, 90];

    protected $signature = 'signing:check-certificate';

    protected $description = 'Alert administrators before the iNDECS signing certificate expires';

    public function handle(): int
    {
        if (! config('signing.enabled')) {
            return self::SUCCESS;
        }
        $pem = $this->certificatePem();
        if ($pem === null) {
            return self::SUCCESS;
        }
        if ($pem === false) {
            $this->error('Sijil tandatangan tidak dapat dibaca (laluan atau kata laluan salah).');

            return self::FAILURE;
        }
        $info = openssl_x509_parse($pem);
        $fingerprint = (string) openssl_x509_fingerprint($pem, 'sha256');
        $validTo = Carbon::createFromTimestamp((int) $info['validTo_time_t']);
        $daysLeft = (int) floor(now()->diffInDays($validTo, false));
        $threshold = collect(self::THRESHOLDS)->first(fn (int $t): bool => $daysLeft <= $t
            && ! DB::table('core.signing_certificate_alerts')->where(['certificate_fingerprint' => $fingerprint, 'threshold_days' => $t])->exists());
        if ($threshold === null) {
            $this->info("Sijil sah {$daysLeft} hari lagi.");

            return self::SUCCESS;
        }
        // Record lower-priority thresholds already passed too, so each threshold alerts at most once.
        foreach (self::THRESHOLDS as $t) {
            if ($t >= $threshold) {
                DB::table('core.signing_certificate_alerts')->insertOrIgnore(['certificate_fingerprint' => $fingerprint, 'threshold_days' => $t, 'sent_at' => now()]);
            }
        }
        $admins = User::query()->where('role', 'system_admin')->where('is_active', true)->get();
        Notification::send($admins, new SigningCertificateExpiring((string) ($info['subject']['CN'] ?? $info['name']),
            $validTo->timezone('Asia/Kuala_Lumpur')->format('d/m/Y'), max(0, $daysLeft), $threshold));
        $this->warn("Amaran {$threshold} hari dihantar kepada {$admins->count()} pentadbir.");

        return self::SUCCESS;
    }

    /** PEM string, null when no certificate is configured, false when it cannot be read. */
    private function certificatePem(): string|false|null
    {
        $pemPath = config('signing.cert_pem_path');
        if (filled($pemPath)) {
            return is_file($pemPath) ? (string) file_get_contents($pemPath) : false;
        }
        $path = (string) config('signing.pkcs12.path');
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        return openssl_pkcs12_read((string) file_get_contents($path), $certs, (string) config('signing.pkcs12.passphrase')) ? $certs['cert'] : false;
    }
}
