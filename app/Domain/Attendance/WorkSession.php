<?php

namespace App\Domain\Attendance;

use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Enums\WorkSessionState;
use App\Models\Punch;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * 1勤務日 (work_date) の有効打刻列から導出される勤務セッション。
 * 状態は保存せず、常に打刻列から導出する (ADR-0003)。
 */
final class WorkSession
{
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

    public function workLocation(): WorkLocation
    {
        return $this->firstPunch()->work_location;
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
