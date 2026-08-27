<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\DailyAttendance;
use App\Http\Controllers\Controller;
use App\Services\AttendanceCalculator;
use App\Support\YearMonth;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function index(Request $request, AttendanceCalculator $calculator): Response
    {
        $timezone = (string) config('attendance.timezone');

        // 不正値・配列クエリは現在月にフォールバックする (YearMonth に一元化)
        $month = $request->query('month');
        if (! YearMonth::isValid($month)) {
            $month = YearMonth::current();
        }

        $summary = $calculator->forMonth($this->authenticatedUser($request), $month);
        $monthStart = CarbonImmutable::parse("{$month}-01", $timezone);

        return Inertia::render('attendance', [
            'month' => $month,
            'prevMonth' => $monthStart->subMonth()->format('Y-m'),
            'nextMonth' => $monthStart->addMonth()->format('Y-m'),
            'days' => $summary->days->map(fn (DailyAttendance $day) => [
                'date' => $day->workDate,
                'weekday' => CarbonImmutable::parse($day->workDate, $timezone)->dayOfWeek,
                'workLocation' => $day->workLocation?->value,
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
        ]);
    }
}
