<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\StaffDirectory;
use App\Support\StaffRecord;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

/**
 * MBSP staff directory ("join_staff/staff", JTMK). Credentials come only from .env
 * (MBSP_STAFF_DIRECTORY_*). Response bodies are never logged: they carry IC numbers.
 */
final class MbspStaffDirectory implements StaffDirectory
{
    private const UNAVAILABLE = 'Direktori kakitangan MBSP tidak tersedia. Cuba semula kemudian.';

    public function find(string $staffNumber): ?StaffRecord
    {
        $config = config('services.mbsp_staff_directory');
        foreach (['url', 'basic_username', 'basic_password', 'api_key', 'api_token'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                throw new RuntimeException('Direktori kakitangan MBSP belum dikonfigurasi.');
            }
        }
        if (parse_url($config['url'], PHP_URL_SCHEME) !== 'https' || $config['api_key'] === 'nostaff') {
            throw new RuntimeException('Konfigurasi direktori kakitangan MBSP tidak sah.');
        }

        try {
            $request = Http::asForm()->accept('*/*')
                ->withBasicAuth($config['basic_username'], $config['basic_password'])
                ->withoutRedirecting()->connectTimeout(5)->timeout(15);
            if (is_string($config['ca_bundle'] ?? null) && trim($config['ca_bundle']) !== '') {
                $request = $request->withOptions(['verify' => $config['ca_bundle']]);
            }
            $response = $request->post($config['url'], [$config['api_key'] => $config['api_token'], 'nostaff' => $staffNumber]);
            if (! $response->successful()) {
                Log::warning('MBSP staff directory returned an unsuccessful response.', ['status' => $response->status()]);

                throw new RuntimeException(self::UNAVAILABLE);
            }
            $payload = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (ConnectionException $exception) {
            Log::warning('MBSP staff directory could not be reached.', ['exception' => $exception::class]);

            throw new RuntimeException(self::UNAVAILABLE);
        } catch (JsonException) {
            Log::warning('MBSP staff directory returned malformed JSON.');

            throw new RuntimeException(self::UNAVAILABLE);
        }

        return $this->record($payload, $staffNumber);
    }

    private function record(mixed $payload, string $staffNumber): ?StaffRecord
    {
        if ($payload === null || $payload === []) {
            return null;
        }
        if (! is_array($payload)) {
            throw new RuntimeException('Respon direktori kakitangan MBSP tidak sah.');
        }
        if (! array_key_exists('NOSTAFF', $payload)) {
            if (($payload['status'] ?? null) !== 'success') {
                Log::warning('MBSP staff directory refused the request.');

                throw new RuntimeException(self::UNAVAILABLE);
            }
            $data = $payload['data'] ?? null;
            $payload = is_array($data) && array_is_list($data) ? ($data[0] ?? null) : $data;
            if ($payload === null || $payload === []) {
                return null;
            }
        }
        if (! is_array($payload) || ! is_scalar($payload['NOSTAFF'] ?? null) || (string) $payload['NOSTAFF'] !== $staffNumber) {
            throw new RuntimeException('Respon direktori kakitangan MBSP tidak sah.');
        }

        $text = fn (string $key): string => is_scalar($payload[$key] ?? null) ? trim((string) $payload[$key]) : '';
        if ($text('NAMASTAFF') === '') {
            throw new RuntimeException('Respon direktori kakitangan MBSP tidak sah: nama kakitangan tiada.');
        }
        $endDate = $text('TRKBERHENTISTAFF');

        return new StaffRecord(
            staffNumber: $staffNumber,
            name: $text('NAMASTAFF'),
            post: $text('JAWATANSTAFF'),
            departmentCode: $text('KODJABATANSTAFF'),
            departmentName: $text('DESCJABATANSTAFF'),
            statusCode: $text('KODSTATUSGAJI'),
            statusName: $text('DESCSTATUSGAJI'),
            endDate: $this->date($endDate),
            email: strtolower($text('EMEL')),
            endDateUnreadable: $endDate !== '' && $this->date($endDate) === null,
        );
    }

    /** MBSP dates look like "31-MAY-25". Anything else, or an impossible date, is null (and refused by the caller). */
    private function date(string $value): ?CarbonImmutable
    {
        if ($value === '' || ! preg_match('/^\d{2}-[A-Za-z]{3}-\d{2}$/', $value)) {
            return null;
        }
        $normalised = strtoupper($value);
        [$day, $month, $year] = explode('-', $normalised);
        try {
            $date = CarbonImmutable::createFromFormat('!d-M-y', "{$day}-".ucfirst(strtolower($month))."-{$year}", 'Asia/Kuala_Lumpur');
        } catch (\Throwable) {
            return null;
        }

        // Reject dates PHP would roll over, such as 31-FEB-25.
        return $date !== false && strtoupper($date->format('d-M-y')) === $normalised ? $date : null;
    }
}
