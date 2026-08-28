<?php

namespace App\Domain\Attendance;

use Carbon\CarbonImmutable;

/**
 * 営業日判定 (ADR-0008): JST の月〜金から祝日と会社休日を除いた日。
 * 社員ごとの所定労働日の差には対応しない。
 */
final class BusinessDays
{
    public static function isBusinessDay(string $date): bool
    {
        $day = CarbonImmutable::parse($date, (string) config('attendance.timezone'));

        if ($day->isWeekend()) {
            return false;
        }

        $holidays = config('attendance.holidays.'.$day->year);
        if (! is_array($holidays)) {
            // 黙って「祝日なし」にすると翌年1月から誤警報が出る (要年次更新)
            throw new \InvalidArgumentException("attendance.holidays.{$day->year} is not configured.");
        }
        $companyHolidays = (array) config('attendance.company_holidays', []);

        return ! in_array($date, $holidays, true)
            && ! in_array($date, $companyHolidays, true);
    }

    /**
     * 対象月の営業日 (日付文字列・昇順)。
     *
     * @return array<int, string>
     */
    public static function inMonth(string $yearMonth): array
    {
        $timezone = (string) config('attendance.timezone');
        $cursor = CarbonImmutable::parse("{$yearMonth}-01", $timezone);
        $end = $cursor->endOfMonth();

        $days = [];
        for (; $cursor->lte($end); $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            if (self::isBusinessDay($date)) {
                $days[] = $date;
            }
        }

        return $days;
    }

    /**
     * 対象月のうち、指定日より前の経過営業日。
     *
     * @return array<int, string>
     */
    public static function elapsedInMonth(string $yearMonth, string $before): array
    {
        return array_values(array_filter(
            self::inMonth($yearMonth),
            fn (string $date) => $date < $before,
        ));
    }
}
