<?php

declare(strict_types=1);

namespace App\Services\Osc;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AgendaEvidenceFile
{
    /**
     * @param  array<string, mixed>  $context
     * @return resource
     */
    public static function open(string $path, string $sha256, string $kind, array $context)
    {
        $disk = Storage::disk('local');
        $stream = $disk->exists($path) ? $disk->readStream($path) : null;
        if (! is_resource($stream)) {
            Log::critical("eOSC+ agenda {$kind} file is missing.", $context);
            abort(409, $kind === 'paper' ? 'Fail kertas kerja tidak sah.' : 'Fail bahan agenda tidak tersedia.');
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (! hash_equals($sha256, hash_final($hash)) || ! rewind($stream)) {
            fclose($stream);
            Log::critical("eOSC+ agenda {$kind} failed its SHA-256 check.", $context);
            abort(409, $kind === 'paper' ? 'Fail kertas kerja tidak sah.' : 'Fail bahan agenda tidak sah.');
        }

        return $stream;
    }

    /** @param resource $stream */
    public static function inline($stream, string $type, string $name): StreamedResponse
    {
        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
