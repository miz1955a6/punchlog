<?php

namespace App\Domain\Attendance;

use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Enums\WorkSessionState;
use App\Models\Punch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * 1勤務日 (work_date) の有効打刻列から導出される勤務セッション。
 * 状態は保存せず、常に打刻列から導出する (ADR-0003)。
 */
final class WorkSession
{
    /** @var array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>|null */
    private ?array $breakIntervals = null;

    private ?bool $complete = null;

    private ?string $timezone = null;

    /**
     * @param  Collection<int, Punch>  $punches  時刻昇順の有効打刻
     */
    private function __construct(private readonly Collection $punches)
    {
        if ($punches->isEmpty()) {
            throw new InvalidArgumentException('A work session requires at least one punch.');
        }
    }

    /**
     * @param  Collection<int, Punch>  $punches
     */
    public static function fromPunches(Collection $punches): self
    {
        // punched_at は秒精度のため、同秒打刻は id で順序を確定させる
        return new self(
            $punches->sortBy([['punched_at', 'asc'], ['id', 'asc']])->values()
        );
    }

    /**
     * @return Collection<int, Punch>
     */
    public function punches(): Collection
    {
        return $this->punches;
    }

    public function workDate(): CarbonInterface
    {
        return $this->firstPunch()->work_date;
    }

    public function lastPunchedAt(): CarbonInterface
    {
        return $this->lastPunch()->punched_at;
    }

    /**
     * 勤務場所は出勤打刻のものを正とする。出勤打刻がない日 (修正申請の途中など) は
     * 最初の打刻で代用する。
     */
    public function workLocation(): WorkLocation
    {
        return ($this->punchOfType(PunchType::ClockIn) ?? $this->firstPunch())->work_location;
    }

    public function clockInAt(): ?CarbonImmutable
    {
        $punch = $this->punchOfType(PunchType::ClockIn);

        return $punch === null ? null : $this->localTime($punch);
    }

    public function clockOutAt(): ?CarbonImmutable
    {
        $punch = $this->punchOfType(PunchType::ClockOut);

        return $punch === null ? null : $this->localTime($punch);
    }

    /**
     * 休憩区間。開始と終了が対になっていないものは含めない
     * (対になっていない休憩が残る場合は isComplete が false になる)。
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function breakIntervals(): array
    {
        if ($this->breakIntervals !== null) {
            return $this->breakIntervals;
        }

        $intervals = [];
        $start = null;

        foreach ($this->punches as $punch) {
            if ($punch->type === PunchType::BreakStart) {
                $start = $this->localTime($punch);
            } elseif ($punch->type === PunchType::BreakEnd && $start !== null) {
                $intervals[] = [$start, $this->localTime($punch)];
                $start = null;
            }
        }

        return $this->breakIntervals = $intervals;
    }

    /**
     * 労働時間を確定できる勤務日か。
     *
     * 出勤・退勤が揃っていること、休憩が対になっていること、休憩が [出勤, 退勤] の
     * 窓の中で順序どおりに並んでいることを要求する。修正申請 (F-03) は打刻列を
     * 全置換するため、集計側は壊れた並びを受け取りうる前提で判定する。
     */
    public function isComplete(): bool
    {
        if ($this->complete !== null) {
            return $this->complete;
        }

        return $this->complete = $this->deriveIsComplete();
    }

    private function deriveIsComplete(): bool
    {
        $clockInAt = $this->clockInAt();
        $clockOutAt = $this->clockOutAt();

        if ($clockInAt === null || $clockOutAt === null) {
            return false;
        }

        // 対になっていない休憩打刻が残っていないか。開始・終了の両方を数える
        // (開始だけを数えると、開始のない休憩終了が素通りする)
        $breakPunches = $this->punches
            ->whereIn('type', [PunchType::BreakStart, PunchType::BreakEnd])
            ->count();

        if ($breakPunches !== count($this->breakIntervals()) * 2) {
            return false;
        }

        $cursor = $clockInAt;
        foreach ($this->breakIntervals() as [$start, $end]) {
            if ($start->lt($cursor) || $end->lte($start) || $end->gt($clockOutAt)) {
                return false;
            }

            $cursor = $end;
        }

        return true;
    }

    /**
     * 実労働区間 = [出勤, 退勤] から休憩区間を除いた区間列。
     * 確定できない勤務日では空を返す。
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function workedIntervals(): array
    {
        if (! $this->isComplete()) {
            return [];
        }

        /** @var CarbonImmutable $clockInAt */
        $clockInAt = $this->clockInAt();
        /** @var CarbonImmutable $clockOutAt */
        $clockOutAt = $this->clockOutAt();

        $intervals = [];
        $cursor = $clockInAt;

        foreach ($this->breakIntervals() as [$start, $end]) {
            if ($cursor->lt($start)) {
                $intervals[] = [$cursor, $start];
            }

            $cursor = $end;
        }

        if ($cursor->lt($clockOutAt)) {
            $intervals[] = [$cursor, $clockOutAt];
        }

        return $intervals;
    }

    private function punchOfType(PunchType $type): ?Punch
    {
        // 不変条件: clock_in / clock_out は勤務日ごとに最大1件 (DB の部分一意
        // インデックスと、同一勤務日2勤務目を拒否するガードが保証する)
        return $this->punches->firstWhere('type', $type);
    }

    /**
     * 打刻時刻を勤務日の暦時刻 (JST) にする。保存は UTC (ADR-0005)。
     */
    private function localTime(Punch $punch): CarbonImmutable
    {
        // 打刻ごとに config を引き直さない (1勤務日で数十回呼ばれる)
        $this->timezone ??= (string) config('attendance.timezone');

        return $punch->punched_at->toImmutable()->setTimezone($this->timezone);
    }

    public function state(): WorkSessionState
    {
        if ($this->punches->contains(fn (Punch $punch) => $punch->type === PunchType::ClockOut)) {
            return WorkSessionState::Finished;
        }

        return $this->lastPunch()->type === PunchType::BreakStart
            ? WorkSessionState::OnBreak
            : WorkSessionState::Working;
    }

    public function isOpen(): bool
    {
        return $this->state() !== WorkSessionState::Finished;
    }

    private function firstPunch(): Punch
    {
        return $this->punches->firstOrFail();
    }

    private function lastPunch(): Punch
    {
        return $this->punches->reverse()->firstOrFail();
    }
}
