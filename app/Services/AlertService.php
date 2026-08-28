<?php

namespace App\Services;

use App\Domain\Attendance\BusinessDays;
use App\Domain\Attendance\MonthlyAttendance;
use App\Domain\Attendance\WorkDate;
use App\Enums\PunchType;
use App\Exceptions\MissingHolidayCalendar;
use App\Models\Assignment;
use App\Models\Closing;
use App\Models\Punch;
use App\Models\User;
use App\Support\YearMonth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * アラート (F-10) と精算幅ウォッチ (F-11)。
 * すべて打刻・集計からの導出値で、専用テーブル・通知基盤は持たない (ADR-0006)。
 * 表示範囲は F-02 の閲覧境界に従う: 上長=直属の部下のみ、管理者=全社員。
 */
class AlertService
{
    public function __construct(private readonly AttendanceCalculator $calculator) {}

    /**
     * @return array{
     *     missing: array<int, array{userId: int, userName: string, dates: array<int, string>}>,
     *     incomplete: array<int, array{userId: int, userName: string, workDate: string}>,
     *     overtime: array<int, array{userId: int, userName: string, overtimeMinutes: int, limitMinutes: int, level: string}>,
     *     settlement: array<int, array{userId: int, userName: string, clientName: string, actualMinutes: int, projectedMinutes: int|null, minMinutes: int|null, maxMinutes: int|null, status: string}>,
     *     calendarError: string|null,
     * }
     */
    public function forViewer(User $viewer): array
    {
        $month = YearMonth::current();
        $today = WorkDate::of(Carbon::now());

        $all = $this->scopedUsers($viewer);
        $active = $all->filter(fn (User $user) => $user->isActive())->values();

        // 打刻の取得を1クエリにまとめる。ユーザーごとに forMonth を呼ぶと
        // 社員数に比例してクエリが増える (非機能要件「N+1 を作らない」)
        $monthly = $this->calculator->forUsers($active, $month);

        $missing = [];
        $settlement = [];
        $calendarError = null;

        try {
            $missing = $this->missingPunches($active, $month, $today);
            $settlement = $this->settlementWatch($active, $month, $today, $monthly);
        } catch (MissingHolidayCalendar $exception) {
            // 営業日が確定できない年。ページ全体を 500 にせず該当セクションだけ止める
            $calendarError = "{$exception->year}年の祝日が未登録のため、打刻漏れと精算幅の集計を停止しています。";
        }

        return [
            'missing' => $missing,
            'incomplete' => $this->incompleteSessions($all, $today),
            'overtime' => $this->overtimeWatch($active, $monthly),
            'settlement' => $settlement,
            'calendarError' => $calendarError,
        ];
    }

    /**
     * @return Collection<int, User>
     */
    private function scopedUsers(User $viewer): Collection
    {
        return User::query()
            ->visibleTo($viewer)
            ->with('assignments')
            ->orderBy('name')
            ->get();
    }

    /**
     * 打刻漏れ: 経過営業日 (今日を除く) のうち出勤打刻のない日。
     * 母集団は在籍中かつ入社日 (作成日) 以降 (ADR-0008)。
     *
     * 締め作業は翌月頭に行うため、未締めの前月も対象に含める。当月しか見ないと
     * 前月の打刻漏れがどの画面にも出ず、給与計算までに直せない。
     * (打刻漏れ自体は締めを止めない。締めを止めるのは ClosingService::close()
     *  が見る 承認待ちの修正申請・未完了勤務・前月の締め解除・締め済み の4つ)
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array{userId: int, userName: string, dates: array<int, string>}>
     */
    private function missingPunches(Collection $users, string $month, string $today): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $previous = CarbonImmutable::parse("{$month}-01")->subMonth()->format('Y-m');
        $elapsed = Closing::isMonthClosed($previous)
            ? BusinessDays::elapsedInMonth($month, $today)
            : [
                ...BusinessDays::elapsedInMonth($previous, $today),
                ...BusinessDays::elapsedInMonth($month, $today),
            ];

        if ($elapsed === []) {
            return [];
        }

        $timezone = (string) config('attendance.timezone');

        $punchedDates = Punch::query()
            ->whereIn('user_id', $users->pluck('id'))
            ->where('type', PunchType::ClockIn)
            ->whereDate('work_date', '>=', $elapsed[0])
            ->whereDate('work_date', '<=', end($elapsed))
            ->get(['user_id', 'work_date'])
            ->groupBy('user_id')
            ->map(fn (Collection $punches) => $punches
                ->map(fn (Punch $punch) => $punch->work_date->toDateString())
                ->all());

        $rows = [];
        foreach ($users as $user) {
            $hiredOn = $user->created_at?->setTimezone($timezone)->toDateString() ?? $today;
            $dates = array_values(array_diff(
                array_filter($elapsed, fn (string $date) => $date >= $hiredOn),
                $punchedDates->get($user->id, []),
            ));

            if ($dates !== []) {
                $rows[] = ['userId' => $user->id, 'userName' => $user->name, 'dates' => $dates];
            }
        }

        return $rows;
    }

    /**
     * 未退勤: 出勤打刻はあるが退勤打刻のない勤務日。
     * 無効化ユーザーも含める (締めブロッカーの解消は管理者の仕事)。
     *
     * 勤務中のセッションの誤報を減らすため、条件を 2 つ課す:
     *
     * - 今日の勤務日は対象外。開いたままなのが正常な状態で、その日のうちに
     *   「打刻し忘れ」かどうかは判定できない
     * - 最終打刻から reclock_in_after_hours (打刻順序の例外と同じ閾値) を経過。
     *   日跨ぎ勤務は前日の勤務日のまま未明まで続くため、日付だけでは足りない
     *
     * 前日夜からの長時間勤務 (前日 22:00 出勤 → 翌 9:00 も勤務中) は依然として
     * 報告される。打刻だけでは「まだ働いている」と「打刻し忘れ」を区別できない
     * ため、ここは見落とすより誤報する側に倒している。
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array{userId: int, userName: string, workDate: string}>
     */
    private function incompleteSessions(Collection $users, string $today): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $cutoff = Carbon::now()
            ->subHours((int) config('attendance.reclock_in_after_hours'))
            ->utc()
            ->format('Y-m-d H:i:s');

        $incomplete = Punch::query()
            ->select('user_id', 'work_date')
            ->whereIn('user_id', $users->pluck('id'))
            ->whereDate('work_date', '<', $today)
            ->groupBy('user_id', 'work_date')
            ->havingRaw(
                'SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) > 0'
                .' AND SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) = 0'
                .' AND MAX(punched_at) <= ?',
                [PunchType::ClockIn->value, PunchType::ClockOut->value, $cutoff],
            );

        return DB::query()->fromSub($incomplete->toBase(), 'incomplete_days')
            ->join('users', 'users.id', '=', 'incomplete_days.user_id')
            ->orderBy('incomplete_days.work_date')
            // 同じ日に複数人が未退勤でも並びが決まるようにする
            ->orderBy('users.id')
            ->get(['users.id as user_id', 'users.name as user_name', 'incomplete_days.work_date'])
            ->map(fn (object $row) => [
                'userId' => (int) $row->user_id,
                'userName' => (string) $row->user_name,
                'workDate' => substr((string) $row->work_date, 0, 10),
            ])
            ->all();
    }

    /**
     * 残業上限接近: 当月の法定外 (丸め前の実時間) が閾値以上のユーザー。
     *
     * @param  Collection<int, User>  $users
     * @param  array<int, MonthlyAttendance>  $monthly
     * @return array<int, array{userId: int, userName: string, overtimeMinutes: int, limitMinutes: int, level: string}>
     */
    private function overtimeWatch(Collection $users, array $monthly): array
    {
        $limit = (int) config('attendance.overtime_limit.monthly_minutes');
        $caution = (float) config('attendance.overtime_limit.caution_ratio');
        $warning = (float) config('attendance.overtime_limit.warning_ratio');

        $rows = [];
        foreach ($users as $user) {
            $overtime = $monthly[$user->id]->overtimeMinutes;
            $ratio = $limit > 0 ? $overtime / $limit : 0;

            if ($ratio >= $caution) {
                $rows[] = [
                    'userId' => $user->id,
                    'userName' => $user->name,
                    'overtimeMinutes' => $overtime,
                    'limitMinutes' => $limit,
                    'level' => $ratio >= $warning ? 'warning' : 'caution',
                ];
            }
        }

        usort($rows, fn (array $a, array $b) => $b['overtimeMinutes'] <=> $a['overtimeMinutes']);

        return $rows;
    }

    /**
     * 精算幅ウォッチ (ADR-0007): 当月の見込み稼働が精算幅を外れる見込みの
     * アサインを検知する。月内に複数のアサインがある場合は 1 件ずつ報告する。
     *
     * 見込み = 実績 + 1営業日あたりの実績 × 残りの営業日。営業日はアサイン期間で
     * 切り出す (月中で開始・終了するアサインを月全体の営業日で割ると、稼働のない
     * 日を分母に含めて見込みが過少になる)。1営業日あたりの実績は営業日の稼働だけ
     * から求める (休日出勤を分子に入れると分母と噛み合わず見込みが水増しされる)。
     *
     * 精算幅は月額契約の値なので、期間が月の一部しかないアサインでは営業日数の
     * 比率で日割りしてから突き合わせる。日割りしないと、フル稼働していても
     * 月中開始のアサインが常に「下限割れ見込み」になる。
     *
     * @param  Collection<int, User>  $users
     * @param  array<int, MonthlyAttendance>  $monthly
     * @return array<int, array{userId: int, userName: string, clientName: string, actualMinutes: int, projectedMinutes: int|null, minMinutes: int|null, maxMinutes: int|null, status: string}>
     */
    private function settlementWatch(Collection $users, string $month, string $today, array $monthly): array
    {
        $businessDays = BusinessDays::inMonth($month);
        $monthDayCount = count($businessDays);

        $rows = [];
        foreach ($users as $user) {
            $assignments = $user->assignments
                ->filter(fn (Assignment $assignment) => $assignment->overlapsMonth($month)
                    && ($assignment->settlement_min_hours !== null || $assignment->settlement_max_hours !== null))
                ->sortBy(fn (Assignment $assignment) => $assignment->starts_on->toDateString());

            if ($assignments->isEmpty()) {
                continue;
            }

            $days = $monthly[$user->id]->days;

            foreach ($assignments as $assignment) {
                $periodDays = array_filter(
                    $businessDays,
                    fn (string $date) => $assignment->coversDay($date),
                );
                $elapsedDays = array_filter(
                    $periodDays,
                    fn (string $date) => $date < $today,
                );

                // 請求ビュー: アサイン期間内の勤務日の実労働 (ADR-0007)
                $worked = $days->filter(fn ($day) => $assignment->coversDay($day->workDate));
                $actual = (int) $worked->sum('actualMinutes');
                // 確定済み (今日より前の営業日) の実績。ここからの平均で残りを見込む
                $completed = (int) $worked
                    ->filter(fn ($day) => in_array($day->workDate, $elapsedDays, true))
                    ->sum('actualMinutes');
                // 休日出勤は営業日の平均に混ぜず、そのまま見込みに加算する
                $offDays = (int) $worked
                    ->filter(fn ($day) => ! in_array($day->workDate, $periodDays, true))
                    ->sum('actualMinutes');

                $projected = $elapsedDays !== []
                    ? (int) round(
                        $completed + $offDays
                        + $completed / count($elapsedDays) * (count($periodDays) - count($elapsedDays))
                    )
                    : null;

                $coverage = $monthDayCount > 0 ? count($periodDays) / $monthDayCount : 0.0;
                $minMinutes = $this->proratedMinutes($assignment->settlement_min_hours, $coverage);
                $maxMinutes = $this->proratedMinutes($assignment->settlement_max_hours, $coverage);

                $status = 'ok';
                if ($projected !== null && $minMinutes !== null && $projected < $minMinutes) {
                    $status = 'below';
                } elseif ($projected !== null && $maxMinutes !== null && $projected > $maxMinutes) {
                    $status = 'above';
                }

                $rows[] = [
                    'userId' => $user->id,
                    'userName' => $user->name,
                    'clientName' => $assignment->client_name,
                    'actualMinutes' => $actual,
                    'projectedMinutes' => $projected,
                    'minMinutes' => $minMinutes,
                    'maxMinutes' => $maxMinutes,
                    'status' => $status,
                ];
            }
        }

        return $rows;
    }

    private function proratedMinutes(?int $hours, float $coverage): ?int
    {
        return $hours === null ? null : (int) round($hours * 60 * $coverage);
    }
}
