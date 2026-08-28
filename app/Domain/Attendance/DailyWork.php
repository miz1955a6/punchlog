<?php

namespace App\Domain\Attendance;

use App\Enums\WorkLocation;
use Carbon\CarbonImmutable;

/**
 * 1勤務日の「打刻だけから確定する値」(ADR-0008 §3 まで)。
 *
 * 法定内・法定外は週40時間の判定を経なければ決まらないため、この型は持たない。
 * 週次の配賦を終えて初めて {@see DailyAttendance} になる。中間状態を
 * 「あとで埋めるプレースホルダ」にしないことで、未確定のまま画面や CSV に
 * 出る経路を型で塞ぐ。
 */
final readonly class DailyWork
{
    public function __construct(
        public string $workDate,
        public WorkLocation $workLocation,
        public ?CarbonImmutable $clockInAt,
        public ?CarbonImmutable $clockOutAt,
        public int $breakMinutes,
        public int $actualMinutes,
        public int $nightMinutes,
        public bool $incomplete,
    ) {}

    /**
     * 労働時間を確定できない勤務日 (出退勤の欠落・休憩の不整合)。
     */
    public static function incomplete(
        string $workDate,
        WorkLocation $workLocation,
        ?CarbonImmutable $clockInAt,
        ?CarbonImmutable $clockOutAt,
    ): self {
        return new self(
            workDate: $workDate,
            workLocation: $workLocation,
            clockInAt: $clockInAt,
            clockOutAt: $clockOutAt,
            breakMinutes: 0,
            actualMinutes: 0,
            nightMinutes: 0,
            incomplete: true,
        );
    }

    /**
     * 週次の配賦結果を載せて確定させる。
     */
    public function settle(int $statutoryMinutes, int $overtimeMinutes): DailyAttendance
    {
        return new DailyAttendance(
            workDate: $this->workDate,
            workLocation: $this->workLocation,
            clockInAt: $this->clockInAt,
            clockOutAt: $this->clockOutAt,
            breakMinutes: $this->breakMinutes,
            actualMinutes: $this->actualMinutes,
            statutoryMinutes: $statutoryMinutes,
            overtimeMinutes: $overtimeMinutes,
            nightMinutes: $this->nightMinutes,
            incomplete: $this->incomplete,
        );
    }
}
