<?php

namespace App\Services;

use App\Domain\Attendance\WorkDate;
use App\Domain\Attendance\WorkSession;
use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Enums\WorkSessionState;
use App\Exceptions\InvalidPunch;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\Punch;
use App\Models\User;
use App\Support\MonthLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 打刻サービス。時刻は必ずサーバー時刻を用いる (F-01)。
 * 打刻順序の検証はユーザー行ロックで直列化する (er-diagram.md)。
 */
class PunchService
{
    public function punch(User $user, PunchType $type, ?WorkLocation $location = null): Punch
    {
        return DB::transaction(function () use ($user, $type, $location): Punch {
            // 同一ユーザーの打刻検証を直列化 (check-then-insert のレース防止)。
            // ロック済みの最新行で無効化を判定する (ADR-0009: 無効化=打刻不可)。
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! $user->isActive()) {
                throw InvalidPunch::userDeactivated();
            }

            $now = Carbon::now();
            $session = $this->latestSession($user);

            $punch = $type === PunchType::ClockIn
                ? $this->clockIn($user, $session, $now, $location)
                : $this->continueSession($user, $session, $type, $now);

            $this->recordAudit($user, $punch);

            return $punch;
        });
    }

    /**
     * 現在の勤務状態 (打刻画面の表示用)。
     */
    public function currentState(User $user): WorkSessionState
    {
        return $this->stateFor($this->latestSession($user));
    }

    /**
     * 取得済みセッションからの状態導出 (追加クエリなし・スナップショット一貫)。
     */
    public function stateFor(?WorkSession $session): WorkSessionState
    {
        if ($session === null) {
            return WorkSessionState::NotStarted;
        }

        if (! $session->isOpen()) {
            $today = WorkDate::of(Carbon::now());

            // 「当日」の判定は勤務日または最終打刻の暦日 (日跨ぎ勤務を朝
            // 退勤した直後も 退勤済 と表示し、誤った再出勤を誘わない)
            $finishedToday = $session->workDate()->toDateString() === $today
                || WorkDate::of($session->lastPunchedAt()) === $today;

            return $finishedToday ? WorkSessionState::Finished : WorkSessionState::NotStarted;
        }

        return $session->state();
    }

    /**
     * 未完了セッションを残したまま新しい勤務日を開始できるか
     * (state-machines.md の再出勤例外を UI に提示するための判定)。
     */
    public function canStartNewDay(WorkSession $session): bool
    {
        $threshold = (float) config('attendance.reclock_in_after_hours');

        return $session->isOpen()
            && ! $session->lastPunchedAt()->copy()->addHours($threshold)->gt(Carbon::now())
            && $session->workDate()->toDateString() !== WorkDate::of(Carbon::now());
    }

    private function clockIn(User $user, ?WorkSession $session, Carbon $now, ?WorkLocation $location): Punch
    {
        $workDate = WorkDate::of($now);

        if ($session !== null && $session->isOpen()) {
            $threshold = (float) config('attendance.reclock_in_after_hours');

            // 8時間以内の再出勤は日跨ぎ勤務中の誤打刻 (state-machines.md)
            if ($session->lastPunchedAt()->copy()->addHours($threshold)->gt($now)) {
                throw InvalidPunch::stillWorking();
            }

            // 同一勤務日の2勤務目は禁止 (深夜出勤の退勤漏れ→同日再出勤)
            if ($session->workDate()->toDateString() === $workDate) {
                throw InvalidPunch::secondSessionSameWorkDay();
            }
        }

        if ($session !== null && ! $session->isOpen() && $session->workDate()->toDateString() === $workDate) {
            throw InvalidPunch::alreadyFinishedToday();
        }

        $this->ensureMonthOpen($workDate);

        return Punch::query()->create([
            'user_id' => $user->id,
            'type' => PunchType::ClockIn,
            'punched_at' => $now,
            'work_date' => $workDate,
            'source' => PunchSource::Web,
            'work_location' => $location ?? $session?->workLocation() ?? WorkLocation::Office,
        ]);
    }

    private function continueSession(User $user, ?WorkSession $session, PunchType $type, Carbon $now): Punch
    {
        if ($session === null || ! $session->isOpen()) {
            throw InvalidPunch::notWorking();
        }

        $state = $session->state();

        // allow-list で判定し、未定義の組み合わせは fail-closed (state-machines.md)
        if (! $state->allows($type)) {
            throw match (true) {
                $state === WorkSessionState::Working && $type === PunchType::BreakEnd => InvalidPunch::notOnBreak(),
                $state === WorkSessionState::OnBreak && $type === PunchType::BreakStart => InvalidPunch::alreadyOnBreak(),
                $state === WorkSessionState::OnBreak && $type === PunchType::ClockOut => InvalidPunch::onBreak(),
                default => InvalidPunch::notWorking(),
            };
        }

        // 締め判定は打刻の暦日ではなく勤務日で行う (state-machines.md)
        $this->ensureMonthOpen($session->workDate()->toDateString());

        return Punch::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'punched_at' => $now,
            'work_date' => $session->workDate()->toDateString(),
            'source' => PunchSource::Web,
            'work_location' => $session->workLocation(),
        ]);
    }

    /**
     * 最新の勤務日に属する勤務セッション (打刻画面の表示にも使用)。
     * 状態導出の対象は常に最新セッションのみで、過去の未完了セッションは
     * F-10 のアラートが扱う。work_date を第一キーにするのは、修正申請で
     * 反映された過去勤務日の打刻 (punched_at が現在セッションより新しい
     * ことがある) に覆い隠されないため。
     */
    public function latestSession(User $user): ?WorkSession
    {
        $lastPunch = Punch::query()
            ->where('user_id', $user->id)
            ->orderByDesc('work_date')
            ->orderByDesc('punched_at')
            ->orderByDesc('id')
            ->first();

        if ($lastPunch === null) {
            return null;
        }

        $punches = Punch::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $lastPunch->work_date)
            ->get();

        return WorkSession::fromPunches($punches);
    }

    private function ensureMonthOpen(string $workDate): void
    {
        $yearMonth = substr($workDate, 0, 7);

        // 締め処理との競合を year_month 単位で直列化 (state-machines.md)。
        // 打刻同士は排他不要のため共有ロック (締め側が排他を取る)。
        MonthLock::acquireShared($yearMonth);

        $closing = Closing::query()
            ->where('year_month', $yearMonth)
            ->first();

        if ($closing !== null && $closing->isClosed()) {
            throw InvalidPunch::monthClosed();
        }
    }

    private function recordAudit(User $user, Punch $punch): void
    {
        AuditLog::query()->create([
            'actor_id' => $user->id,
            'action' => 'punch.created',
            'auditable_type' => 'punch',
            'auditable_id' => $punch->id,
            'after' => [
                'type' => $punch->type->value,
                'punched_at' => $punch->punched_at->toIso8601String(),
                'work_date' => $punch->work_date->toDateString(),
                'work_location' => $punch->work_location->value,
                'source' => $punch->source->value,
            ],
        ]);
    }
}
