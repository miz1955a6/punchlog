<?php

namespace App\Services;

use App\Domain\Attendance\DailyAttendance;
use App\Domain\Attendance\MonthlyAttendance;
use App\Enums\PunchType;
use App\Models\Punch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * 月次集計サービス (ADR-0008)。punches を唯一の入力とする導出値 (ADR-0003)。
 *
 * - 法定外 = 日8時間超 + 週40時間超(日8h超計上分を週累計から除外して判定)
 * - 週40h超は「累計40hを超過した勤務日」に帰属し、その日の月に計上する
 * - 深夜 = 休憩控除後の実労働のうち暦時刻 22:00〜5:00 に重なる部分
 * - 丸めは既定なし。monthly_30min のみ月次合計に適用(昭63.3.14基発150号)
 */
class AttendanceCalculator
{
    public function forMonth(User $user, string $yearMonth): MonthlyAttendance
    {
        $timezone = (string) config('attendance.timezone');
        $monthStart = CarbonImmutable::parse("{$yearMonth}-01", $timezone);
        $monthEnd = $monthStart->endOfMonth();
        // 週40h判定のため、対象月の初日を含む週の週初まで遡って取得する
        $rangeStart = $this->weekStart($monthStart);

        $punchesByDate = Punch::query()
            ->where('user_id', $user->id)
            // whereDate で日付として比較する (SQLite は date 列を日時文字列で
            // 保存するため、文字列 between だと境界日が落ちる)
            ->whereDate('work_date', '>=', $rangeStart->toDateString())
            ->whereDate('work_date', '<=', $monthEnd->toDateString())
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Punch $punch) => $punch->work_date->toDateString());

        /** @var array<string, array<string, mixed>> $days */
        $days = [];
        foreach ($punchesByDate as $date => $punches) {
            $days[$date] = $this->summarizeDay((string) $date, $punches);
        }
        ksort($days);

        $days = $this->attributeWeeklyOvertime($days);

        $monthDays = collect($days)
            ->filter(fn (array $day) => str_starts_with($day['date'], $yearMonth))
            ->values();

        $dtos = $monthDays->map(fn (array $day) => new DailyAttendance(
            workDate: $day['date'],
            workLocation: $day['location'],
            clockInAt: $day['clock_in'],
            clockOutAt: $day['clock_out'],
            breakMinutes: $day['break'],
            actualMinutes: $day['actual'],
            statutoryMinutes: $day['statutory'],
            overtimeMinutes: $day['overtime'],
            nightMinutes: $day['night'],
            incomplete: $day['incomplete'],
        ));

        $overtime = (int) $monthDays->sum('overtime');
        $night = (int) $monthDays->sum('night');
        $overSixty = max(0, $overtime - (int) config('attendance.sixty_hour_boundary_minutes'));

        return new MonthlyAttendance(
            yearMonth: $yearMonth,
            days: $dtos,
            actualMinutes: (int) $monthDays->sum('actual'),
            statutoryMinutes: (int) $monthDays->sum('statutory'),
            overtimeMinutes: $overtime,
            overtimeOverSixtyMinutes: $overSixty,
            nightMinutes: $night,
            incompleteCount: $monthDays->where('incomplete', true)->count(),
            roundedOvertimeMinutes: $this->roundMonthly($overtime - $overSixty) + $this->roundMonthly($overSixty),
            roundedOvertimeOverSixtyMinutes: $this->roundMonthly($overSixty),
            roundedNightMinutes: $this->roundMonthly($night),
        );
    }

    /**
     * 1勤務日の打刻列から休憩控除後の実労働・休憩・深夜を導出する。
     *
     * @param  Collection<int, Punch>  $punches  punched_at 昇順
     * @return array<string, mixed>
     */
    private function summarizeDay(string $date, Collection $punches): array
    {
        $timezone = (string) config('attendance.timezone');
        // 不変条件: clock_in / clock_out は勤務日ごとに最大1件 (DB部分一意
        // インデックス+同一勤務日2勤務目の拒否ガードが保証する)
        $clockIn = $punches->firstWhere('type', PunchType::ClockIn);
        $clockOut = $punches->firstWhere('type', PunchType::ClockOut);
        $location = $clockIn !== null
            ? $clockIn->work_location
            : $punches->firstOrFail()->work_location;

        // 退勤(または出勤)がない日は確定不能。労働時間は算出しない (ADR-0008)
        if ($clockIn === null || $clockOut === null) {
            return [
                'date' => $date,
                'location' => $location,
                'clock_in' => $clockIn?->punched_at->toImmutable()->setTimezone($timezone),
                'clock_out' => $clockOut?->punched_at->toImmutable()->setTimezone($timezone),
                'break' => 0, 'actual' => 0, 'statutory' => 0, 'overtime' => 0, 'night' => 0,
                'incomplete' => true,
            ];
        }

        $clockInAt = $clockIn->punched_at->toImmutable()->setTimezone($timezone);
        $clockOutAt = $clockOut->punched_at->toImmutable()->setTimezone($timezone);

        // 休憩区間 (状態機械により開始/終了は必ず対になっている)
        $breaks = [];
        $breakStart = null;
        foreach ($punches as $punch) {
            if ($punch->type === PunchType::BreakStart) {
                $breakStart = $punch->punched_at->toImmutable()->setTimezone($timezone);
            } elseif ($punch->type === PunchType::BreakEnd && $breakStart !== null) {
                $breaks[] = [$breakStart, $punch->punched_at->toImmutable()->setTimezone($timezone)];
                $breakStart = null;
            }
        }

        // 実労働区間 = [出勤, 退勤] から休憩区間を除いた区間列
        $segments = [];
        $cursor = $clockInAt;
        foreach ($breaks as [$start, $end]) {
            if ($cursor->lt($start)) {
                $segments[] = [$cursor, $start];
            }
            $cursor = $end;
        }
        if ($cursor->lt($clockOutAt)) {
            $segments[] = [$cursor, $clockOutAt];
        }

        return [
            'date' => $date,
            'location' => $location,
            'clock_in' => $clockInAt,
            'clock_out' => $clockOutAt,
            'break' => (int) collect($breaks)
                ->sum(fn (array $pair) => $pair[0]->diffInMinutes($pair[1])),
            'actual' => (int) collect($segments)
                ->sum(fn (array $pair) => $pair[0]->diffInMinutes($pair[1])),
            'statutory' => 0, 'overtime' => 0,
            'night' => (int) collect($segments)
                ->sum(fn (array $pair) => $this->nightMinutes($pair[0], $pair[1])),
            'incomplete' => false,
        ];
    }

    /**
     * 週単位で法定内/法定外を確定する (ADR-0008 §2)。
     *
     * 日8h超は当日の法定外。週の累計は日8h超計上分を除いた base(=min(実労働, 8h))
     * で数え、40hを超過した分を「超過が発生した勤務日」の法定外に加算する。
     *
     * @param  array<string, array<string, mixed>>  $days  勤務日昇順
     * @return array<string, array<string, mixed>>
     */
    private function attributeWeeklyOvertime(array $days): array
    {
        $dailyLimit = (int) config('attendance.statutory.daily_minutes');
        $weeklyLimit = (int) config('attendance.statutory.weekly_minutes');
        $timezone = (string) config('attendance.timezone');

        $cumulative = [];
        foreach ($days as $date => $day) {
            if ($day['incomplete']) {
                continue;
            }

            $week = $this->weekStart(CarbonImmutable::parse($date, $timezone))->toDateString();
            $before = $cumulative[$week] ?? 0;

            $base = min($day['actual'], $dailyLimit);
            $after = $before + $base;
            $cumulative[$week] = $after;

            $weeklyOvertime = max(0, $after - max($weeklyLimit, $before));
            $dailyOvertime = max(0, $day['actual'] - $dailyLimit);

            $days[$date]['overtime'] = $dailyOvertime + $weeklyOvertime;
            $days[$date]['statutory'] = $base - $weeklyOvertime;
        }

        return $days;
    }

    /**
     * 実労働区間と深夜帯 (config night_shift、既定 22:00〜翌5:00) の重なり
     * (ADR-0008 §3)。深夜帯は日跨ぎ (start > end) を前提とし、タイムゾーンは
     * DST のない Asia/Tokyo を前提とする (壁時計演算)。
     */
    private function nightMinutes(CarbonImmutable $start, CarbonImmutable $end): int
    {
        [$startHour, $startMinute] = $this->parseTime((string) config('attendance.night_shift.start'));
        [$endHour, $endMinute] = $this->parseTime((string) config('attendance.night_shift.end'));

        $minutes = 0;

        // 区間が触れる各暦日について [0:00〜end) と [start〜24:00) の窓と交差を取る
        for ($day = $start->startOfDay(); $day->lte($end); $day = $day->addDay()) {
            $minutes += $this->overlap($start, $end, $day, $day->setTime($endHour, $endMinute));
            $minutes += $this->overlap($start, $end, $day->setTime($startHour, $startMinute), $day->addDay());
        }

        return $minutes;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseTime(string $time): array
    {
        [$hour, $minute] = explode(':', $time);

        return [(int) $hour, (int) $minute];
    }

    private function overlap(
        CarbonImmutable $start,
        CarbonImmutable $end,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
    ): int {
        $from = $start->max($windowStart);
        $to = $end->min($windowEnd);

        return $from->lt($to) ? (int) $from->diffInMinutes($to) : 0;
    }

    private function weekStart(CarbonImmutable $date): CarbonImmutable
    {
        $startDay = match ((string) config('attendance.statutory.week_starts_on')) {
            'monday' => CarbonInterface::MONDAY,
            default => CarbonInterface::SUNDAY,
        };

        return $date->startOfWeek($startDay);
    }

    /**
     * 月次合計への丸め (ADR-0008 §1)。既定は丸めなし。
     * monthly_30min: 1時間未満の端数を30分未満切り捨て・30分以上切り上げ。
     */
    private function roundMonthly(int $minutes): int
    {
        if ((string) config('attendance.rounding.mode') !== 'monthly_30min') {
            return $minutes;
        }

        $remainder = $minutes % 60;

        return $remainder < 30 ? $minutes - $remainder : $minutes + (60 - $remainder);
    }
}
