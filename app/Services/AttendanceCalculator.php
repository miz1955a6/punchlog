<?php

namespace App\Services;

use App\Domain\Attendance\DailyAttendance;
use App\Domain\Attendance\DailyWork;
use App\Domain\Attendance\MonthlyAttendance;
use App\Domain\Attendance\Rounding;
use App\Domain\Attendance\WorkSession;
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
        return $this->forUsers(collect([$user]), $yearMonth)[$user->id];
    }

    /**
     * 複数ユーザーの月次集計をまとめて行う。
     *
     * 打刻の取得を1クエリにまとめるためにある。ユーザーごとに forMonth を
     * 呼ぶと人数分のクエリが出る (非機能要件「N+1 を作らない」)。
     *
     * 戻り値は渡した $users の user_id だけをキーに持つ。別の集合で引くと
     * 未定義キーになるため、呼び出し側は渡したものと同じ集合を回すこと。
     * 人数が多い場合は呼び出し側でチャンクする (打刻を一度に載せないため)。
     *
     * @param  Collection<int, User>  $users
     * @return array<int, MonthlyAttendance> user_id をキーとする
     */
    public function forUsers(Collection $users, string $yearMonth): array
    {
        if (preg_match('/^\d{4}-\d{2}$/', $yearMonth) !== 1) {
            throw new InvalidArgumentException("Year month must be in Y-m format, got \"{$yearMonth}\".");
        }

        if ($users->isEmpty()) {
            return [];
        }

        $monthStart = CarbonImmutable::parse("{$yearMonth}-01", $this->timezone);
        $monthEnd = $monthStart->endOfMonth();
        // 週40h判定のため、対象月の初日を含む週の週初まで遡って取得する
        $rangeStart = $this->weekStart($monthStart);

        $punchesByUser = Punch::query()
            ->whereIn('user_id', $users->pluck('id'))
            // whereDate で日付として比較する (SQLite は date 列を日時文字列で
            // 保存するため、文字列 between だと境界日が落ちる)
            ->whereDate('work_date', '>=', $rangeStart->toDateString())
            ->whereDate('work_date', '<=', $monthEnd->toDateString())
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $summaries = [];
        foreach ($users as $user) {
            $summaries[$user->id] = $this->summarize(
                $punchesByUser->get($user->id, collect()),
                $yearMonth,
            );
        }

        return $summaries;
    }

    /**
     * 1ユーザー分の打刻列から月次集計を組み立てる。
     *
     * @param  Collection<int, Punch>  $punches  対象期間の有効打刻 (時刻昇順)
     */
    private function summarize(Collection $punches, string $yearMonth): MonthlyAttendance
    {
        $punchesByDate = $punches->groupBy(fn (Punch $punch) => $punch->work_date->toDateString());

        /** @var array<string, DailyWork> $days */
        $days = [];
        foreach ($punchesByDate as $date => $punches) {
            $days[(string) $date] = $this->summarizeDay((string) $date, $punches);
        }
        ksort($days);

        $monthDays = collect($this->attributeWeeklyOvertime($days))
            ->filter(fn (DailyAttendance $day) => str_starts_with($day->workDate, $yearMonth))
            ->values();

        $overtime = (int) $monthDays->sum(fn (DailyAttendance $day) => $day->overtimeMinutes);
        $night = (int) $monthDays->sum(fn (DailyAttendance $day) => $day->nightMinutes);
        $overSixty = max(0, $overtime - $this->sixtyBoundary);

        return new MonthlyAttendance(
            yearMonth: $yearMonth,
            days: $monthDays,
            actualMinutes: (int) $monthDays->sum(fn (DailyAttendance $day) => $day->actualMinutes),
            statutoryMinutes: (int) $monthDays->sum(fn (DailyAttendance $day) => $day->statutoryMinutes),
            overtimeMinutes: $overtime,
            overtimeOverSixtyMinutes: $overSixty,
            nightMinutes: $night,
            incompleteCount: $monthDays->filter(fn (DailyAttendance $day) => $day->incomplete)->count(),
            // 割増区分ごとに丸めて合算する。over60 が正のとき 60h 以下分は
            // ちょうど 3600 (60の倍数) のため、合計への丸めと恒等になる
            roundedOvertimeMinutes: $this->roundMonthly($overtime - $overSixty) + $this->roundMonthly($overSixty),
            roundedOvertimeOverSixtyMinutes: $this->roundMonthly($overSixty),
            roundedNightMinutes: $this->roundMonthly($night),
        );
    }

    /**
     * 1勤務日の打刻列から、打刻だけで確定する値を導出する。
     *
     * 「その日に何が起きたか」(出退勤・休憩区間・確定できるか) の解釈は
     * WorkSession が唯一の持ち主。ここで打刻列を読み直すと、打刻順序と
     * 勤務場所の解釈が二重化する。
     *
     * @param  Collection<int, Punch>  $punches  punched_at 昇順
     */
    private function summarizeDay(string $date, Collection $punches): DailyWork
    {
        $session = WorkSession::fromPunches($punches);

        // 出退勤の欠落・休憩の不整合がある日は確定不能。労働時間は算出しない (ADR-0008)
        if (! $session->isComplete()) {
            return DailyWork::incomplete(
                workDate: $date,
                workLocation: $session->workLocation(),
                clockInAt: $session->clockInAt(),
                clockOutAt: $session->clockOutAt(),
            );
        }

        $breaks = $session->breakIntervals();
        $worked = $session->workedIntervals();

        return new DailyWork(
            workDate: $date,
            workLocation: $session->workLocation(),
            clockInAt: $session->clockInAt(),
            clockOutAt: $session->clockOutAt(),
            // 秒は区間合計後に1回だけ切り捨てる (区間ごとの切り捨てで過少計上しない)
            breakMinutes: (int) collect($breaks)
                ->sum(fn (array $pair) => $pair[0]->diffInMinutes($pair[1])),
            actualMinutes: (int) collect($worked)
                ->sum(fn (array $pair) => $pair[0]->diffInMinutes($pair[1])),
            nightMinutes: (int) collect($worked)
                ->sum(fn (array $pair) => $this->nightMinutes($pair[0], $pair[1])),
            incomplete: false,
        );
    }

    /**
     * 週単位で法定内/法定外を確定する (ADR-0008 §2)。
     *
     * 日8h超は当日の法定外。週の累計は日8h超計上分を除いた base(=min(実労働, 8h))
     * で数え、40hを超過した分を「超過が発生した勤務日」の法定外に加算する。
     *
     * @param  array<string, DailyWork>  $days  勤務日昇順
     * @return array<string, DailyAttendance>
     */
    private function attributeWeeklyOvertime(array $days): array
    {
        $cumulative = [];
        $settled = [];

        foreach ($days as $date => $day) {
            if ($day->incomplete) {
                $settled[$date] = $day->settle(statutoryMinutes: 0, overtimeMinutes: 0);

                continue;
            }

            $week = $this->weekStart(CarbonImmutable::parse($date, $this->timezone))->toDateString();
            $before = $cumulative[$week] ?? 0;

            $base = min($day->actualMinutes, $this->dailyLimit);
            $after = $before + $base;
            $cumulative[$week] = $after;

            $weeklyOvertime = max(0, $after - max($this->weeklyLimit, $before));
            $dailyOvertime = max(0, $day->actualMinutes - $this->dailyLimit);

            $settled[$date] = $day->settle(
                statutoryMinutes: $base - $weeklyOvertime,
                overtimeMinutes: $dailyOvertime + $weeklyOvertime,
            );
        }

        return $settled;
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
        return Rounding::monthly($minutes, $this->roundingMode);
    }
}
