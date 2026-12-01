<?php

namespace App\Support;

final class GoogleTagId
{
    private const PATTERN = '/^(G-[A-Z0-9]{4,20}|GT-[A-Z0-9]{4,20}|AW-[0-9]{4,20}|GTM-[A-Z0-9]{4,12})$/';

    public const INVALID_MESSAGE = 'Format Google Tag ID tidak valid. Contoh: G-XXXXXXXXXX atau GTM-XXXXXXX.';

    public static function normalize(?string $value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return $value === '' ? null : $value;
    }

    public static function isValid(?string $value): bool
    {
        return $value !== null && preg_match(self::PATTERN, $value) === 1;
    }

    /** Returns the normalized ID only when it is valid, otherwise null. */
    public static function sanitize(?string $value): ?string
    {
        $normalized = self::normalize($value);

        return self::isValid($normalized) ? $normalized : null;
    }
}
