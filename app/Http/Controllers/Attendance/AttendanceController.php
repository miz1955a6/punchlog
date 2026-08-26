<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\DailyAttendance;
use App\Http\Controllers\Controller;
use App\Services\AttendanceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function index(Request $request, AttendanceCalculator $calculator): Response
    {
        $timezone = (string) config('attendance.timezone');
        $current = CarbonImmutable::now($timezone)->format('Y-m');

        // 配列クエリ (?month[]=) でも 500 にせずフォールバックする
        $month = $request->query('month', $current);
        if (! is_string($month) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $month = $current;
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
