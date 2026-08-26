<?php

namespace App\Domain\Attendance;

use Illuminate\Support\Collection;

/**
 * 1ユーザー×1ヶ月の集計結果 (ADR-0008)。
 *
 * - raw 値(分)は丸めなしの実時間。アラート判定 (F-10/F-11) はこちらを使う
 * - rounded* は config の丸めモード適用後の給与用値。既定 (none) では raw と同値
 * - overtimeOverSixtyMinutes は overtimeMinutes の内数 (労基法37条 50%割増区分)
 */
final readonly class MonthlyAttendance
{
    /**
     * @param  Collection<int, DailyAttendance>  $days  対象月の日別集計 (勤務日昇順)
     */
    public function __construct(
        public string $yearMonth,
        public Collection $days,
        public int $actualMinutes,
        public int $statutoryMinutes,
        public int $overtimeMinutes,
        public int $overtimeOverSixtyMinutes,
        public int $nightMinutes,
        public int $incompleteCount,
        public int $roundedOvertimeMinutes,
        public int $roundedOvertimeOverSixtyMinutes,
        public int $roundedNightMinutes,
    ) {}
}
