<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Aritmética decimal exacta para dinero (2 decimales) y cantidades de
 * inventario (3 decimales). Nunca usar float para estos valores.
 */
final class Dec
{
    public static function money(BigDecimal|string|int|float|null $value): BigDecimal
    {
        return self::of($value)->toScale(2, RoundingMode::HALF_UP);
    }

    public static function qty(BigDecimal|string|int|float|null $value): BigDecimal
    {
        return self::of($value)->toScale(3, RoundingMode::HALF_UP);
    }

    public static function cost(BigDecimal|string|int|float|null $value): BigDecimal
    {
        return self::of($value)->toScale(6, RoundingMode::HALF_UP);
    }

    public static function of(BigDecimal|string|int|float|null $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        return BigDecimal::of(is_float($value) ? (string) round($value, 6) : (string) $value);
    }

    /** División con la escala indicada (por defecto, costos). */
    public static function div(BigDecimal|string|int $a, BigDecimal|string|int $b, int $scale = 6): BigDecimal
    {
        $divisor = self::of($b);
        if ($divisor->isZero()) {
            return BigDecimal::zero()->toScale($scale);
        }

        return self::of($a)->dividedBy($divisor, $scale, RoundingMode::HALF_UP);
    }

    public static function max(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isGreaterThan($b) ? $a : $b;
    }

    public static function min(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isLessThan($b) ? $a : $b;
    }
}
