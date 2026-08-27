<?php

namespace App\Services;

use App\Enums\CorrectionRequestStatus;
use App\Enums\PunchType;
use App\Exceptions\InvalidClosing;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\CorrectionRequest;
use App\Models\Punch;
use App\Models\User;
use App\Support\MonthLock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 月次締め (state-machines.md 月次締め / F-06)。
 * 締め・解除は year_month の排他ロックを取り、打刻・申請 (共有ロック) と
 * 直列化する。ガード: pending 申請なし・未完了勤務なし。
 */
class ClosingService
{
    public function close(User $admin, string $yearMonth): Closing
    {
        return DB::transaction(function () use ($admin, $yearMonth): Closing {
            MonthLock::acquire($yearMonth);

            $closing = Closing::query()->where('year_month', $yearMonth)->lockForUpdate()->first();
            if ($closing !== null && $closing->isClosed()) {
                throw InvalidClosing::alreadyClosed();
            }

            if ($this->pendingCorrectionCount($yearMonth) > 0) {
                throw InvalidClosing::pendingCorrections();
            }

            if ($this->incompleteSessionCount($yearMonth) > 0) {
                throw InvalidClosing::incompleteSessions();
            }

            if ($closing === null) {
                $closing = Closing::query()->create([
                    'year_month' => $yearMonth,
                    'closed_at' => Carbon::now(),
                    'closed_by' => $admin->id,
                ]);
            } else {
                // 解除後の再締め。reopened_at を null に戻し、履歴は監査ログが持つ
                $closing->update([
                    'closed_at' => Carbon::now(),
                    'closed_by' => $admin->id,
                    'reopened_at' => null,
                    'reopened_by' => null,
                ]);
            }

            $this->audit($admin, $closing, 'closing.closed');

            return $closing;
        });
    }

    public function reopen(User $admin, string $yearMonth): Closing
    {
        return DB::transaction(function () use ($admin, $yearMonth): Closing {
            MonthLock::acquire($yearMonth);

            $closing = Closing::query()->where('year_month', $yearMonth)->lockForUpdate()->first();
            if ($closing === null || ! $closing->isClosed()) {
                throw InvalidClosing::notClosed();
            }

            // 週40h集計は週単位のため、最終週が翌月に食い込む場合は翌月が
            // 開いていることを要求する (ADR-0008 締め解除の運用注意を強制)
            if ($this->lastWeekSpillsIntoNextMonth($yearMonth)
                && Closing::isMonthClosed($this->nextMonth($yearMonth))) {
                throw InvalidClosing::nextMonthClosed();
            }

            $closing->update(['reopened_at' => Carbon::now(), 'reopened_by' => $admin->id]);

            $this->audit($admin, $closing, 'closing.reopened');

            return $closing;
        });
    }

    public function pendingCorrectionCount(string $yearMonth): int
    {
        [$start, $end] = $this->monthRange($yearMonth);

        return CorrectionRequest::query()
            ->where('status', CorrectionRequestStatus::Pending)
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->count();
    }

    /**
     * 未完了勤務 (出勤あり・退勤なしの勤務日) の件数。全ユーザー対象。
     */
    public function incompleteSessionCount(string $yearMonth): int
    {
        [$start, $end] = $this->monthRange($yearMonth);

        $incompleteDays = Punch::query()
            ->select('user_id', 'work_date')
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->groupBy('user_id', 'work_date')
            ->havingRaw(
                'SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) > 0 AND SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) = 0',
                [PunchType::ClockIn->value, PunchType::ClockOut->value],
            );

        // groupBy 付きクエリの count() は最初のグループの件数を返すため、
        // サブクエリに包んで行数を数える
        return DB::query()->fromSub($incompleteDays->toBase(), 'incomplete_days')->count();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function monthRange(string $yearMonth): array
    {
        $start = CarbonImmutable::parse("{$yearMonth}-01", (string) config('attendance.timezone'));

        return [$start->toDateString(), $start->endOfMonth()->toDateString()];
    }

    private function nextMonth(string $yearMonth): string
    {
        return CarbonImmutable::parse("{$yearMonth}-01")->addMonth()->format('Y-m');
    }

    private function lastWeekSpillsIntoNextMonth(string $yearMonth): bool
    {
        $monthEnd = CarbonImmutable::parse("{$yearMonth}-01", (string) config('attendance.timezone'))->endOfMonth();
        $weekStartDay = match ((string) config('attendance.statutory.week_starts_on')) {
            'monday' => CarbonInterface::MONDAY,
            default => CarbonInterface::SUNDAY,
        };

        // 月末日が週の最終日でなければ、その週は翌月に食い込む
        return ! $monthEnd->startOfWeek($weekStartDay)->addDays(6)->isSameDay($monthEnd);
    }

    private function audit(User $admin, Closing $closing, string $action): void
    {
        AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => $action,
            'auditable_type' => 'closing',
            'auditable_id' => $closing->id,
            'after' => [
                'year_month' => $closing->year_month,
                'closed_at' => $closing->closed_at->toIso8601String(),
                'reopened_at' => $closing->reopened_at?->toIso8601String(),
            ],
        ]);
    }
}
