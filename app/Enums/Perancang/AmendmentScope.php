<?php

namespace App\Enums\Perancang;

/** Workshop PRC-004: how much of an approved Kebenaran Merancang a Pindaan changes. */
enum AmendmentScope: string
{
    case Keseluruhan = 'keseluruhan';
    case Tambahan = 'tambahan';
    case Sebahagian = 'sebahagian';

    public const AMENDMENT_TYPE = 'Pindaan Kebenaran Merancang';

    public const AMENDMENT_CATEGORY = 'Pindaan Pelan';

    public static function appliesTo(?string $category, ?string $type): bool
    {
        return $type === self::AMENDMENT_TYPE || $category === self::AMENDMENT_CATEGORY;
    }

    public function label(): string
    {
        return match ($this) {
            self::Keseluruhan => 'Pindaan Keseluruhan (KM belum dibangunkan, pindaan keseluruhan)',
            self::Tambahan => 'Pindaan Tambahan (KM telah dibangunkan, tambahan pembangunan)',
            self::Sebahagian => 'Pindaan Sebahagian (KM belum dibangunkan, hanya sebahagian pembangunan berubah)',
        };
    }
}
