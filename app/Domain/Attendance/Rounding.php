<?php

namespace App\Domain\Attendance;

/**
 * 月次合計への丸め (ADR-0008 §1)。給与用 (rounding.mode) と
 * 請求用 (billing_rounding.mode) の両方から使う。
 */
final class Rounding
{
    public static function monthly(int $minutes, string $mode): int
    {
        if ($mode !== 'monthly_30min') {
            return $minutes;
        }

        $remainder = $minutes % 60;

        return $remainder < 30 ? $minutes - $remainder : $minutes + (60 - $remainder);
    }
}
