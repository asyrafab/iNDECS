<?php

declare(strict_types=1);

/** Minimise the directory response before it reaches either storage or the browser. */
function mbsp_directory_profile(string $number, ?array $config = null, ?callable $send = null): ?array
{
    if (! preg_match('/^[0-9]{1,30}$/D', $number)) {
        return null;
    }
    try {
        if ($config === null) {
            $file = dirname(__DIR__).'/data/staff-directory.json';
            if (! is_file($file)) {
                return null;
            }
            $config = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        }
        foreach (['url', 'basic_username', 'basic_password', 'api_key', 'api_token'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                return null;
            }
        }
        if (parse_url($config['url'], PHP_URL_SCHEME) !== 'https' || $config['api_key'] === 'nostaff') {
            return null;
        }
        $body = [$config['api_key'] => $config['api_token'], 'nostaff' => $number];
        if ($send === null) {
            $send = static function (array $settings, array $body): mixed {
                $curl = curl_init($settings['url']);
                $raw = '';
                $options = [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($body),
                    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
                    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                    CURLOPT_USERPWD => $settings['basic_username'].':'.$settings['basic_password'],
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT => 6,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw): int {
                        if (strlen($raw) + strlen($chunk) > 65536) {
                            return 0;
                        }
                        $raw .= $chunk;

                        return strlen($chunk);
                    },
                ];
                if (is_string($settings['ca_bundle'] ?? null) && $settings['ca_bundle'] !== '') {
                    $options[CURLOPT_CAINFO] = $settings['ca_bundle'];
                }
                curl_setopt_array($curl, $options);
                $ok = curl_exec($curl);
                $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if ($ok === false || $status !== 200) {
                    throw new RuntimeException('Directory unavailable');
                }

                return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            };
        }
        $row = $send($config, $body);
        if (is_array($row) && array_key_exists('status', $row)) {
            if (($row['status'] ?? null) !== 'success' || ! is_array($row['data'] ?? null)
                || count($row['data']) !== 1 || ! is_array($row['data'][0] ?? null)) {
                return null;
            }
            $row = $row['data'][0];
        }
        if (! is_array($row) || ! is_scalar($row['NOSTAFF'] ?? null)
            || (string) $row['NOSTAFF'] !== $number
            || ! is_string($row['NAMASTAFF'] ?? null) || trim($row['NAMASTAFF']) === '') {
            return null;
        }

        return [
            'name' => trim($row['NAMASTAFF']),
            'post' => is_string($row['JAWATANSTAFF'] ?? null) ? trim($row['JAWATANSTAFF']) : '',
            'unit' => is_string($row['DESCJABATANSTAFF'] ?? null) ? trim($row['DESCJABATANSTAFF']) : '',
        ];
    } catch (Throwable $error) {
        error_log('[bengkel-urs] MBSP directory unavailable: '.$error::class);

        return null;
    }
}
