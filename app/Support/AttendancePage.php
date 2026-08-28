<?php

namespace App\Support;

use App\Domain\Attendance\DailyAttendance;
use App\Domain\Attendance\MonthlyAttendance;
use Carbon\CarbonImmutable;

/**
 * 勤怠画面 (自分の勤怠・メンバーの勤怠) に渡す props の組み立て。
 * 2画面で同じ表を描くため、整形はここ1箇所に置く。
 */
class AttendancePage
{
    /**
     * @return array<string, mixed>
     */
    public static function props(MonthlyAttendance $summary, string $month): array
    {
        $timezone = (string) config('attendance.timezone');
        $monthStart = CarbonImmutable::parse("{$month}-01", $timezone);

        return [
            'month' => $month,
            'prevMonth' => $monthStart->subMonth()->format('Y-m'),
            'nextMonth' => $monthStart->addMonth()->format('Y-m'),
            'days' => $summary->days->map(fn (DailyAttendance $day) => [
                'date' => $day->workDate,
                'weekday' => CarbonImmutable::parse($day->workDate, $timezone)->dayOfWeek,
                'workLocation' => $day->workLocation->value,
                'clockIn' => $day->clockInAt?->format('H:i'),
                'clockOut' => $day->clockOutAt?->format('H:i'),
                'breakMinutes' => $day->breakMinutes,
                'actualMinutes' => $day->actualMinutes,
                'overtimeMinutes' => $day->overtimeMinutes,
                'nightMinutes' => $day->nightMinutes,
                'incomplete' => $day->incomplete,
            ])->values(),
            'totals' => [
                'actualMinutes' => $summary->actualMinutes,
                'statutoryMinutes' => $summary->statutoryMinutes,
                'overtimeMinutes' => $summary->overtimeMinutes,
                'overtimeOverSixtyMinutes' => $summary->overtimeOverSixtyMinutes,
                'nightMinutes' => $summary->nightMinutes,
                'incompleteCount' => $summary->incompleteCount,
            ],
        ];
    }
}
