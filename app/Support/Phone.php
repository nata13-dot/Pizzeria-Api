<?php

namespace App\Support;

/** Teléfonos: solo dígitos; quita +52/52 si quedan más de 10. */
final class Phone
{
    public static function normalize(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '52')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 13 && str_starts_with($digits, '521')) {
            $digits = substr($digits, 3);
        }

        return $digits === '' ? null : $digits;
    }

    public static function isValid(?string $phone): bool
    {
        $n = self::normalize($phone);

        return $n !== null && strlen($n) >= 10 && strlen($n) <= 15;
    }
}
