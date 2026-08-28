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
            $previous = $this->previousMonth($yearMonth);
            $previousSpills = $this->lastWeekSpillsIntoNextMonth($previous);

            // 前月ガードが関わる場合は前月ロックも取り、reopen(前月) と直列化する。
            // デッドロック防止のため常に月の昇順で取得する
            $this->acquireOrdered($previousSpills ? [$previous, $yearMonth] : [$yearMonth]);

            $closing = Closing::query()->where('year_month', $yearMonth)->lockForUpdate()->first();
            if ($closing !== null && $closing->isClosed()) {
                throw InvalidClosing::alreadyClosed();
            }

            // 対称スピルガード: 前月が「締め解除中」のままこの月を締めると、
            // 前月最終週の週40h判定がこの月の労働で変動し得る (ADR-0008)
            if ($previousSpills) {
                $previousClosing = Closing::query()->where('year_month', $previous)->first();
                if ($previousClosing !== null && ! $previousClosing->isClosed()) {
                    throw InvalidClosing::previousMonthReopened();
                }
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
            $spills = $this->lastWeekSpillsIntoNextMonth($yearMonth);

            // 翌月ガードが関わる場合は翌月ロックも取り、close(翌月) と直列化する
            $this->acquireOrdered($spills ? [$yearMonth, $this->nextMonth($yearMonth)] : [$yearMonth]);

            $closing = Closing::query()->where('year_month', $yearMonth)->lockForUpdate()->first();
            if ($closing === null || ! $closing->isClosed()) {
                throw InvalidClosing::notClosed();
            }

            // 週40h集計は週単位のため、最終週が翌月に食い込む場合は翌月が
            // 開いていることを要求する (ADR-0008 締め解除の運用注意を強制)
            if ($spills && Closing::isMonthClosed($this->nextMonth($yearMonth))) {
                throw InvalidClosing::nextMonthClosed();
            }

            $closing->update(['reopened_at' => Carbon::now(), 'reopened_by' => $admin->id]);

            $this->audit($admin, $closing, 'closing.reopened');

            return $closing;
        });
    }

    /**
     * 個人データの持ち出しの記録 (F-08 / ADR-0009)。単一レコードを指さない
     * イベントのため、独立した auditable_type で記録する。
     */
    public function auditCsvExport(User $admin, string $yearMonth, int $rowCount): void
    {
        AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => 'csv.exported',
            'auditable_type' => 'csv_export',
            'auditable_id' => 0,
            'after' => ['year_month' => $yearMonth, 'rows' => $rowCount],
        ]);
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
    /**
     * 締めのブロッカーとなる未完了勤務の件数。
     *
     * F-10 の未退勤アラート (AlertService) と条件が異なるのは意図的。締めは
     * 「その月に開いたままの勤務が 1 件でもあれば確定できない」ので、当日分も
     * 経過時間も問わず数える。アラートは「対応が必要な放置」を出す画面なので、
     * 勤務中を除外する。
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

    private function previousMonth(string $yearMonth): string
    {
        return CarbonImmutable::parse("{$yearMonth}-01")->subMonth()->format('Y-m');
    }

    /**
     * @param  array<int, string>  $yearMonths
     */
    private function acquireOrdered(array $yearMonths): void
    {
        sort($yearMonths); // 'Y-m' は辞書順=時系列順
        foreach ($yearMonths as $yearMonth) {
            MonthLock::acquire($yearMonth);
        }
    }

    private function lastWeekSpillsIntoNextMonth(string $yearMonth): bool
    {
        $monthEnd = CarbonImmutable::parse("{$yearMonth}-01", (string) config('attendance.timezone'))->endOfMonth();
        // AttendanceCalculator と同じく、不正値は黙って週起算を変えず例外にする
        $weekStartDay = match ((string) config('attendance.statutory.week_starts_on')) {
            'sunday' => CarbonInterface::SUNDAY,
            'monday' => CarbonInterface::MONDAY,
            default => throw new \InvalidArgumentException('attendance.statutory.week_starts_on must be sunday or monday.'),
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
