<?php

namespace App\Domain\Attendance;

use Carbon\CarbonInterface;

/**
 * 勤務日の導出 (ADR-0005): UTC で保存された打刻時刻を JST に変換した暦日。
 * 打刻・修正申請の反映・ファクトリはすべてこのヘルパーを経由し、
 * work_date の導出ロジックを1箇所に保つ。
 */
final class WorkDate
{
    public static function of(CarbonInterface $instant): string
    {
        return $instant->copy()
            ->setTimezone((string) config('attendance.timezone'))
            ->toDateString();
    }
}
