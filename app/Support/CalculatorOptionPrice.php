<?php

namespace App\Support;

final class CalculatorOptionPrice
{
    /** Canonical option rows store six decimal places. Zero represents a missing price. */
    public static function firstPositive(mixed ...$values): ?float
    {
        foreach ($values as $value) {
            if (is_numeric($value)) {
                $price = round((float) $value, 6);
                if (is_finite($price) && $price > 0) {
                    return $price;
                }
            }
        }

        return null;
    }
}
