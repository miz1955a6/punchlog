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
use InvalidArgumentException;

/**
 * 月次集計サービス (ADR-0008)。punches を唯一の入力とする導出値 (ADR-0003)。
 *
 * - 法定外 = 日8時間超 + 週40時間超(日8h超計上分を週累計から除外して判定)
 * - 週40h超は「累計40hを超過した勤務日」に帰属し、その日の月に計上する
 * - 深夜 = 休憩控除後の実労働のうち config night_shift の帯に重なる部分
 * - 丸めは既定なし。monthly_30min のみ月次合計に適用(昭63.3.14基発150号)
 * - タイムゾーンは DST のないゾーン (Asia/Tokyo) を前提とする (壁時計演算)
 */
class AttendanceCalculator
{
    private readonly string $timezone;

    private readonly string $nightStart;

    private readonly string $nightEnd;

    private readonly int $dailyLimit;

    private readonly int $weeklyLimit;

    private readonly int $weekStartDay;

    private readonly int $sixtyBoundary;

    private readonly string $roundingMode;

    public function __construct()
    {
        $this->timezone = (string) config('attendance.timezone');
        $this->nightStart = (string) config('attendance.night_shift.start');
        $this->nightEnd = (string) config('attendance.night_shift.end');
        $this->dailyLimit = (int) config('attendance.statutory.daily_minutes');
        $this->weeklyLimit = (int) config('attendance.statutory.weekly_minutes');
        $this->sixtyBoundary = (int) config('attendance.sixty_hour_boundary_minutes');
        $this->roundingMode = (string) config('attendance.rounding.mode');

        $this->weekStartDay = match ((string) config('attendance.statutory.week_starts_on')) {
            'sunday' => CarbonInterface::SUNDAY,
            'monday' => CarbonInterface::MONDAY,
            default => throw new InvalidArgumentException('attendance.statutory.week_starts_on must be sunday or monday.'),
        };
    }

    public function forMonth(User $user, string $yearMonth): MonthlyAttendance
    {
        if (preg_match('/^\d{4}-\d{2}$/', $yearMonth) !== 1) {
            throw new InvalidArgumentException("Year month must be in Y-m format, got \"{$yearMonth}\".");
        }

        $monthStart = CarbonImmutable::parse("{$yearMonth}-01", $this->timezone);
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
        $overSixty = max(0, $overtime - $this->sixtyBoundary);

        return new MonthlyAttendance(
            yearMonth: $yearMonth,
            days: $dtos,
            actualMinutes: (int) $monthDays->sum('actual'),
            statutoryMinutes: (int) $monthDays->sum('statutory'),
            overtimeMinutes: $overtime,
            overtimeOverSixtyMinutes: $overSixty,
            nightMinutes: $night,
            incompleteCount: $monthDays->where('incomplete', true)->count(),
            // 割増区分ごとに丸めて合算する。over60 が正のとき 60h 以下分は
            // ちょうど 3600 (60の倍数) のため、合計への丸めと恒等になる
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
        // 不変条件: clock_in / clock_out は勤務日ごとに最大1件 (DB部分一意
        // インデックス+同一勤務日2勤務目の拒否ガードが保証する)
        $clockIn = $punches->firstWhere('type', PunchType::ClockIn);
        $clockOut = $punches->firstWhere('type', PunchType::ClockOut);
        $location = $clockIn !== null
            ? $clockIn->work_location
            : $punches->firstOrFail()->work_location;

        $incompleteDay = [
            'date' => $date,
            'location' => $location,
            'clock_in' => $clockIn?->punched_at->toImmutable()->setTimezone($this->timezone),
            'clock_out' => $clockOut?->punched_at->toImmutable()->setTimezone($this->timezone),
            'break' => 0, 'actual' => 0, 'statutory' => 0, 'overtime' => 0, 'night' => 0,
            'incomplete' => true,
        ];

        // 出勤・退勤がない日は確定不能。労働時間は算出しない (ADR-0008)
        if ($clockIn === null || $clockOut === null) {
            return $incompleteDay;
        }

        $clockInAt = $clockIn->punched_at->toImmutable()->setTimezone($this->timezone);
        $clockOutAt = $clockOut->punched_at->toImmutable()->setTimezone($this->timezone);

        // 休憩区間 (状態機械により開始/終了は必ず対になっている)
        $breaks = [];
        $breakStart = null;
        foreach ($punches as $punch) {
            if ($punch->type === PunchType::BreakStart) {
                $breakStart = $punch->punched_at->toImmutable()->setTimezone($this->timezone);
            } elseif ($punch->type === PunchType::BreakEnd && $breakStart !== null) {
                $breaks[] = [$breakStart, $punch->punched_at->toImmutable()->setTimezone($this->timezone)];
                $breakStart = null;
            }
        }

        // 防御: 対になっていない休憩、[出勤, 退勤] の窓を外れた・順序の壊れた
        // 休憩を含む日は確定不能として扱う (修正申請経由の不整合データ対策)
        if ($breakStart !== null || ! $this->breaksAreConsistent($breaks, $clockInAt, $clockOutAt)) {
            return $incompleteDay;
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
            // 秒は区間合計後に1回だけ切り捨てる (区間ごとの切り捨てで過少計上しない)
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
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $breaks
     */
    private function breaksAreConsistent(array $breaks, CarbonImmutable $clockInAt, CarbonImmutable $clockOutAt): bool
    {
        $cursor = $clockInAt;
        foreach ($breaks as [$start, $end]) {
            if ($start->lt($cursor) || $end->lte($start) || $end->gt($clockOutAt)) {
                return false;
            }
            $cursor = $end;
        }

        return true;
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
        $cumulative = [];
        foreach ($days as $date => $day) {
            if ($day['incomplete']) {
                continue;
            }

            $week = $this->weekStart(CarbonImmutable::parse($date, $this->timezone))->toDateString();
            $before = $cumulative[$week] ?? 0;

            $base = min($day['actual'], $this->dailyLimit);
            $after = $before + $base;
            $cumulative[$week] = $after;

            $weeklyOvertime = max(0, $after - max($this->weeklyLimit, $before));
            $dailyOvertime = max(0, $day['actual'] - $this->dailyLimit);

            $days[$date]['overtime'] = $dailyOvertime + $weeklyOvertime;
            $days[$date]['statutory'] = $base - $weeklyOvertime;
        }

        return $days;
    }

    /**
     * 実労働区間と深夜帯の重なり (ADR-0008 §3)。分は呼び出し側で合計後に
     * 1回だけ切り捨てるため float で返す。
     */
    private function nightMinutes(CarbonImmutable $start, CarbonImmutable $end): float
    {
        $minutes = 0.0;

        // 区間が触れる各暦日について深夜窓との交差を取る。日跨ぎ帯 (start > end、
        // 例 22:00〜5:00) は [0:00〜end) と [start〜24:00) の2窓、
        // 日内帯 (start < end) は [start〜end) の1窓
        for ($day = $start->startOfDay(); $day->lte($end); $day = $day->addDay()) {
            $windowStart = $day->setTimeFromTimeString($this->nightStart);
            $windowEnd = $day->setTimeFromTimeString($this->nightEnd);

            if ($windowStart->gt($windowEnd)) {
                $minutes += $this->overlap($start, $end, $day, $windowEnd);
                $minutes += $this->overlap($start, $end, $windowStart, $day->addDay());
            } else {
                $minutes += $this->overlap($start, $end, $windowStart, $windowEnd);
            }
        }

        return $minutes;
    }

    private function overlap(
        CarbonImmutable $start,
        CarbonImmutable $end,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
    ): float {
        $from = $start->max($windowStart);
        $to = $end->min($windowEnd);

        return $from->lt($to) ? $from->diffInMinutes($to) : 0.0;
    }

    private function weekStart(CarbonImmutable $date): CarbonImmutable
    {
        return $date->startOfWeek($this->weekStartDay);
    }

    /**
     * 月次合計への丸め (ADR-0008 §1)。既定は丸めなし。
     * monthly_30min: 1時間未満の端数を30分未満切り捨て・30分以上切り上げ。
     */
    private function roundMonthly(int $minutes): int
    {
        if ($this->roundingMode !== 'monthly_30min') {
            return $minutes;
        }

        $remainder = $minutes % 60;

        return $remainder < 30 ? $minutes - $remainder : $minutes + (60 - $remainder);
    }
}
