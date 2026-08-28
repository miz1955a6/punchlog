<?php

namespace App\Services;

use App\Domain\Attendance\BusinessDays;
use App\Domain\Attendance\WorkDate;
use App\Enums\PunchType;
use App\Models\Assignment;
use App\Models\Punch;
use App\Models\User;
use App\Support\YearMonth;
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
     *     missing: array<int, array{userName: string, dates: array<int, string>}>,
     *     incomplete: array<int, array{userName: string, workDate: string}>,
     *     overtime: array<int, array{userName: string, overtimeMinutes: int, limitMinutes: int, level: string}>,
     *     settlement: array<int, array{userName: string, clientName: string, actualMinutes: int, projectedMinutes: int|null, minMinutes: int|null, maxMinutes: int|null, status: string}>,
     * }
     */
    public function forViewer(User $viewer): array
    {
        $month = YearMonth::current();
        $today = WorkDate::of(Carbon::now());

        $active = $this->scopedUsers($viewer, includeDeactivated: false);
        $all = $this->scopedUsers($viewer, includeDeactivated: true);

        return [
            'missing' => $this->missingPunches($active, $month, $today),
            'incomplete' => $this->incompleteSessions($all),
            'overtime' => $this->overtimeWatch($active, $month),
            'settlement' => $this->settlementWatch($active, $month, $today),
        ];
    }

    /**
     * @return Collection<int, User>
     */
    private function scopedUsers(User $viewer, bool $includeDeactivated): Collection
    {
        return User::query()
            ->when(! $viewer->isAdmin(), fn ($query) => $query->where('manager_id', $viewer->id))
            ->when(! $includeDeactivated, fn ($query) => $query->active())
            ->with('assignments')
            ->orderBy('name')
            ->get();
    }

    /**
     * 打刻漏れ: 当月の経過営業日 (今日を除く) のうち出勤打刻のない日。
     * 母集団は在籍中かつ入社日 (作成日) 以降 (ADR-0008)。
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array{userName: string, dates: array<int, string>}>
     */
    private function missingPunches(Collection $users, string $month, string $today): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $elapsed = BusinessDays::elapsedInMonth($month, $today);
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
                $rows[] = ['userName' => $user->name, 'dates' => $dates];
            }
        }

        return $rows;
    }

    /**
     * 未退勤: 出勤打刻はあるが退勤打刻のない勤務日 (全期間)。
     * 無効化ユーザーも含める (締めブロッカーの解消は管理者の仕事)。
     *
     * 勤務中のセッションを打刻漏れとして誤報しないよう、最終打刻から
     * reclock_in_after_hours (打刻順序の例外と同じ閾値) を過ぎたものだけを報告する。
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array{userName: string, workDate: string}>
     */
    private function incompleteSessions(Collection $users): array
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
            ->get(['users.name as user_name', 'incomplete_days.work_date'])
            ->map(fn (object $row) => [
                'userName' => (string) $row->user_name,
                'workDate' => substr((string) $row->work_date, 0, 10),
            ])
            ->all();
    }

    /**
     * 残業上限接近: 当月の法定外 (丸め前の実時間) が閾値以上のユーザー。
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array{userName: string, overtimeMinutes: int, limitMinutes: int, level: string}>
     */
    private function overtimeWatch(Collection $users, string $month): array
    {
        $limit = (int) config('attendance.overtime_limit.monthly_minutes');
        $caution = (float) config('attendance.overtime_limit.caution_ratio');
        $warning = (float) config('attendance.overtime_limit.warning_ratio');

        $rows = [];
        foreach ($users as $user) {
            $overtime = $this->calculator->forMonth($user, $month)->overtimeMinutes;
            $ratio = $limit > 0 ? $overtime / $limit : 0;

            if ($ratio >= $caution) {
                $rows[] = [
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
     * アサインを検知する。見込み = 実績 ÷ 経過営業日 × 営業日。
     *
     * 営業日はアサイン期間で切り出す。月中で開始・終了するアサインを月全体の
     * 営業日で割ると、稼働のない日を分母に含めて見込みが過少になるため。
     * 月内に複数のアサインがある場合は 1 件ずつ報告する。
     *
     * @param  Collection<int, User>  $users
     * @return array<int, array{userName: string, clientName: string, actualMinutes: int, projectedMinutes: int|null, minMinutes: int|null, maxMinutes: int|null, status: string}>
     */
    private function settlementWatch(Collection $users, string $month, string $today): array
    {
        $businessDays = BusinessDays::inMonth($month);

        $rows = [];
        foreach ($users as $user) {
            $assignments = $user->assignments
                ->filter(fn (Assignment $assignment) => $assignment->overlapsMonth($month)
                    && ($assignment->settlement_min_hours !== null || $assignment->settlement_max_hours !== null))
                ->sortBy(fn (Assignment $assignment) => $assignment->starts_on->toDateString());

            if ($assignments->isEmpty()) {
                continue;
            }

            $days = $this->calculator->forMonth($user, $month)->days;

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
                $actual = (int) $days
                    ->filter(fn ($day) => $assignment->coversDay($day->workDate))
                    ->sum('actualMinutes');

                $projected = $elapsedDays !== []
                    ? (int) round($actual / count($elapsedDays) * count($periodDays))
                    : null;

                $minMinutes = $assignment->settlement_min_hours !== null ? $assignment->settlement_min_hours * 60 : null;
                $maxMinutes = $assignment->settlement_max_hours !== null ? $assignment->settlement_max_hours * 60 : null;

                $status = 'ok';
                if ($projected !== null && $minMinutes !== null && $projected < $minMinutes) {
                    $status = 'below';
                } elseif ($projected !== null && $maxMinutes !== null && $projected > $maxMinutes) {
                    $status = 'above';
                }

                $rows[] = [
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
}
