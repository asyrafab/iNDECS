<?php

declare(strict_types=1);

namespace App\Services\Signing;

/** KEJ-001: 12-character public verification codes without look-alike characters (no 0/O/1/I). */
final class VerificationCode
{
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    /** Uppercases and drops every character outside the alphabet (hyphens, spaces, look-alikes). */
    public static function normalise(string $input): string
    {
        return (string) preg_replace('/[^'.self::ALPHABET.']/', '', strtoupper($input));
    }

    public static function format(string $code): string
    {
        return implode('-', str_split($code, 4));
    }
}
