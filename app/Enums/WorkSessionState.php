<?php

namespace App\Enums;

/**
 * 勤務セッションの状態 (state-machines.md 打刻順序)。
 */
enum WorkSessionState: string
{
    case NotStarted = 'not_started';
    case Working = 'working';
    case OnBreak = 'on_break';
    case Finished = 'finished';

    /**
     * 許可される打刻の allow-list (state-machines.md の遷移表)。
     * 未定義の組み合わせは fail-closed で拒否される。
     */
    public function allows(PunchType $type): bool
    {
        return match ($this) {
            self::NotStarted => $type === PunchType::ClockIn,
            self::Working => in_array($type, [PunchType::BreakStart, PunchType::ClockOut], true),
            self::OnBreak => $type === PunchType::BreakEnd,
            self::Finished => false,
        };
    }
}
