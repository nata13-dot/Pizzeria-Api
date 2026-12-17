<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Texto amigable para cantidades: 1500 g → "1.5 kg", 3 pza → "3 pzas". */
final class Units
{
    public static function format(BigDecimal|string $quantity, string $unit): string
    {
        $q = Dec::of($quantity);
        $abs = $q->abs();
        [$value, $label] = match (true) {
            $unit === 'g' && $abs->isGreaterThanOrEqualTo(1000) => [Dec::div($q, 1000, 3), 'kg'],
            $unit === 'ml' && $abs->isGreaterThanOrEqualTo(1000) => [Dec::div($q, 1000, 3), 'L'],
            $unit === 'pza' => [$q, $abs->isEqualTo(1) ? 'pza' : 'pzas'],
            default => [$q, $unit],
        };
        $text = rtrim(rtrim((string) $value->toScale(3, RoundingMode::HALF_UP), '0'), '.');

        return $text.' '.$label;
    }
}
