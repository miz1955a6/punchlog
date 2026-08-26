<?php

namespace App\Domain\Attendance;

use App\Enums\WorkLocation;
use Carbon\CarbonImmutable;

/**
 * 1勤務日の集計結果 (ADR-0008)。すべて打刻からの導出値であり、分単位。
 * incomplete の日は労働時間を算出しない(確定不能。F-10 で解消を促す)。
 */
final readonly class DailyAttendance
{
    public function __construct(
        public string $workDate,
        public ?WorkLocation $workLocation,
        public ?CarbonImmutable $clockInAt,
        public ?CarbonImmutable $clockOutAt,
        public int $breakMinutes,
        public int $actualMinutes,
        public int $statutoryMinutes,
        public int $overtimeMinutes,
        public int $nightMinutes,
        public bool $incomplete,
    ) {}
}
