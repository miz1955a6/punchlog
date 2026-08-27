<?php

namespace App\Services;

use App\Domain\Attendance\WorkDate;
use App\Enums\CorrectionRequestStatus;
use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Exceptions\InvalidCorrection;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\CorrectionRequest;
use App\Models\Punch;
use App\Models\User;
use App\Support\MonthLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 修正申請 (state-machines.md 承認時の反映仕様)。
 *
 * - 申請作成時にサーバー側で機械検証する (打刻順序・未来時刻・勤務日整合)。
 *   修正申請はサーバー時刻統制の唯一の例外経路のため、承認者の目視に依存しない
 * - 承認は「全置換+楽観ロック」: 現在の有効打刻列が before と一致する場合のみ、
 *   全打刻を論理削除して after を source=correction で作成する
 */
class CorrectionRequestService
{
    /**
     * @param  array<int, array{type: string, punched_at: string, work_location: string}>  $afterPunches
     *                                                                                                    punched_at は JST の 'Y-m-d H:i'
     */
    public function submit(User $user, string $workDate, array $afterPunches, string $reason): CorrectionRequest
    {
        return DB::transaction(function () use ($user, $workDate, $afterPunches, $reason): CorrectionRequest {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            MonthLock::acquireShared(substr($workDate, 0, 7));

            if (Closing::isMonthClosed(substr($workDate, 0, 7))) {
                throw InvalidCorrection::monthClosed();
            }

            $after = $this->normalizeAfter($afterPunches, $workDate);
            $before = $this->snapshot($user, $workDate);

            if ($before === $after) {
                throw InvalidCorrection::noChange();
            }

            try {
                $request = CorrectionRequest::query()->create([
                    'user_id' => $user->id,
                    'work_date' => $workDate,
                    'before_punches' => $before,
                    'after_punches' => $after,
                    'reason' => $reason,
                    'status' => CorrectionRequestStatus::Pending,
                ]);
            } catch (QueryException) {
                // 部分一意インデックス (user_id, work_date) WHERE pending
                throw InvalidCorrection::pendingExists();
            }

            $this->audit($user, $request, 'correction.requested');

            return $request;
        });
    }

    public function approve(User $reviewer, CorrectionRequest $request): void
    {
        DB::transaction(function () use ($reviewer, $request): void {
            $request = CorrectionRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            User::query()->whereKey($request->user_id)->lockForUpdate()->firstOrFail();

            $workDate = $request->work_date->toDateString();
            MonthLock::acquireShared(substr($workDate, 0, 7));

            if ($request->status !== CorrectionRequestStatus::Pending) {
                throw InvalidCorrection::alreadyReviewed();
            }

            if (Closing::isMonthClosed(substr($workDate, 0, 7))) {
                throw InvalidCorrection::monthClosed();
            }

            // 楽観ロック: 申請後に打刻が変わっていれば承認不可 (再申請を促す)
            $requester = $request->requester();
            if ($this->snapshot($requester, $workDate) !== $request->before_punches) {
                throw InvalidCorrection::staleBefore();
            }

            // 全置換: 現在の有効打刻を論理削除し、after を correction として作成
            $current = $this->activePunches($requester, $workDate);
            foreach ($current as $punch) {
                $punch->update(['correction_request_id' => $request->id]);
                $punch->delete();
            }

            foreach ($this->normalizeAfter($request->after_punches, $workDate) as $item) {
                Punch::query()->create([
                    'user_id' => $requester->id,
                    'type' => $item['type'],
                    'punched_at' => $this->toInstant($item['punched_at']),
                    'work_date' => $workDate,
                    'source' => PunchSource::Correction,
                    'work_location' => $item['work_location'],
                    'correction_request_id' => $request->id,
                ]);
            }

            $request->update([
                'status' => CorrectionRequestStatus::Approved,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => Carbon::now(),
            ]);

            $this->audit($reviewer, $request, 'correction.approved');
        });
    }

    public function reject(User $reviewer, CorrectionRequest $request, string $comment): void
    {
        DB::transaction(function () use ($reviewer, $request, $comment): void {
            $request = CorrectionRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($request->status !== CorrectionRequestStatus::Pending) {
                throw InvalidCorrection::alreadyReviewed();
            }

            $request->update([
                'status' => CorrectionRequestStatus::Rejected,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => Carbon::now(),
                'review_comment' => $comment,
            ]);

            $this->audit($reviewer, $request, 'correction.rejected');
        });
    }

    /**
     * 現在の有効打刻列のスナップショット (分精度・時刻昇順)。
     *
     * @return array<int, array{type: string, punched_at: string, work_location: string}>
     */
    public function snapshot(User $user, string $workDate): array
    {
        return $this->activePunches($user, $workDate)
            ->map(fn (Punch $punch) => [
                'type' => $punch->type->value,
                'punched_at' => $punch->punched_at
                    ->setTimezone((string) config('attendance.timezone'))
                    ->format('Y-m-d H:i'),
                'work_location' => $punch->work_location->value,
            ])
            ->all();
    }

    /**
     * @return Collection<int, Punch>
     */
    private function activePunches(User $user, string $workDate): Collection
    {
        return Punch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * after 打刻列の機械検証 (打刻順序・時刻昇順・未来時刻・勤務日整合)。
     * 空配列は「勤務日ごと削除」の申請として許可する。
     *
     * @param  array<int, array{type: string, punched_at: string, work_location: string}>  $afterPunches
     * @return array<int, array{type: string, punched_at: string, work_location: string}>
     */
    private function normalizeAfter(array $afterPunches, string $workDate): array
    {
        if ($afterPunches === []) {
            return [];
        }

        $items = collect($afterPunches)
            ->map(fn (array $item) => [
                'type' => PunchType::from($item['type']),
                'at' => $this->toInstant($item['punched_at']),
                'work_location' => WorkLocation::from($item['work_location'])->value,
            ])
            ->sortBy('at')
            ->values();

        $now = Carbon::now();
        $previous = null;
        $state = 'not_started';

        foreach ($items as $item) {
            if ($item['at']->gt($now)) {
                throw InvalidCorrection::futureTime();
            }

            if ($previous !== null && ! $item['at']->gt($previous)) {
                throw InvalidCorrection::invalidSequence();
            }
            $previous = $item['at'];

            // 完全な打刻列の状態機械: 出勤で始まり退勤で終わる
            $state = match (true) {
                $state === 'not_started' && $item['type'] === PunchType::ClockIn => 'working',
                $state === 'working' && $item['type'] === PunchType::BreakStart => 'on_break',
                $state === 'on_break' && $item['type'] === PunchType::BreakEnd => 'working',
                $state === 'working' && $item['type'] === PunchType::ClockOut => 'finished',
                default => throw InvalidCorrection::invalidSequence(),
            };
        }

        if ($state !== 'finished') {
            throw InvalidCorrection::invalidSequence();
        }

        /** @var array{type: PunchType, at: CarbonImmutable, work_location: string} $first */
        $first = $items->first();
        if (WorkDate::of($first['at']) !== $workDate) {
            throw InvalidCorrection::workDateMismatch();
        }

        return $items
            ->map(fn (array $item) => [
                'type' => $item['type']->value,
                'punched_at' => $item['at']->format('Y-m-d H:i'),
                'work_location' => $item['work_location'],
            ])
            ->all();
    }

    private function toInstant(string $jstDateTime): CarbonImmutable
    {
        return CarbonImmutable::parse($jstDateTime, (string) config('attendance.timezone'));
    }

    private function audit(User $actor, CorrectionRequest $request, string $action): void
    {
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'auditable_type' => 'correction_request',
            'auditable_id' => $request->id,
            'before' => ['punches' => $request->before_punches],
            'after' => ['punches' => $request->after_punches, 'status' => $request->status->value],
        ]);
    }
}
